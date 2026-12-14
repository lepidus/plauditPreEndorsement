<?php

namespace APP\plugins\generic\plauditPreEndorsement\classes;

use GuzzleHttp\Exception\ClientException;
use APP\core\Application;
use APP\publication\Publication;
use APP\submission\Submission;
use APP\plugins\generic\plauditPreEndorsement\classes\facades\Repo;
use PKP\core\Core;
use APP\plugins\generic\plauditPreEndorsement\classes\endorsement\Endorsement;
use APP\plugins\generic\plauditPreEndorsement\classes\PlauditClient;
use APP\plugins\generic\plauditPreEndorsement\classes\CrossrefClient;
use APP\plugins\generic\plauditPreEndorsement\classes\OrcidClient;
use APP\plugins\generic\plauditPreEndorsement\classes\api\APIKeyEncryption;

class EndorsementService
{
    public const MANUAL_SENDING_STATUSES = [
        Endorsement::STATUS_CONFIRMED,
        Endorsement::STATUS_COULDNT_COMPLETE,
    ];

    private $plugin;
    private $contextId;
    private $orcidClient;
    private $crossrefClient;

    public function __construct($contextId, $plugin)
    {
        $this->plugin = $plugin;
        $this->contextId = $contextId;
        $this->crossrefClient = new CrossrefClient();
        $this->orcidClient = new OrcidClient($plugin, $contextId);
    }

    public function setCrossrefClient($crossrefClient)
    {
        $this->crossrefClient = $crossrefClient;
    }

    public function setOrcidClient($orcidClient)
    {
        $this->orcidClient = $orcidClient;
    }

    /**
     * Conditions under which the workflow offers the manual sending of an
     * endorsement to Plaudit: the current publication of the submission is
     * published and the endorsement was confirmed by the endorser (or a
     * previous sending could not be completed).
     */
    public static function canSendManually(Endorsement $endorsement, Publication $currentPublication): bool
    {
        return $currentPublication->getData('status') == Submission::STATUS_PUBLISHED
            && in_array((int) $endorsement->getStatus(), self::MANUAL_SENDING_STATUSES, true);
    }

    public static function canEdit(Endorsement $endorsement, Publication $currentPublication): bool
    {
        $status = $endorsement->getStatus();
        $isPending = is_null($status) || (int) $status === Endorsement::STATUS_NOT_CONFIRMED;

        return $isPending
            && (int) $endorsement->getPublicationId() === (int) $currentPublication->getId()
            && (int) $currentPublication->getData('status') !== Submission::STATUS_PUBLISHED;
    }

    public static function canDelete(Endorsement $endorsement, Publication $currentPublication, bool $userHasEditorialAccess): bool
    {
        if ($userHasEditorialAccess) {
            return true;
        }

        return self::canEdit($endorsement, $currentPublication);
    }

    /**
     * Sends an endorsement just confirmed by the endorser when the publication
     * of the endorser link is already published.
     */
    public function sendConfirmedEndorsementIfPublished(Endorsement $endorsement, Publication $publication): void
    {
        if ($publication->getData('status') == Submission::STATUS_PUBLISHED) {
            $this->sendEndorsement($endorsement);
        }
    }

    public function sendEndorsement($endorsement, $needCheckMessageWasLoggedToday = false)
    {
        $publication = Repo::publication()->get($endorsement->getPublicationId());
        $validationResult = $this->validateEndorsementSending($endorsement, $publication);

        if ($validationResult == 'ok') {
            $this->sendEndorsementToPlaudit($endorsement, $publication);
        } else {
            $submissionId = $publication->getData('submissionId');
            if ($validationResult == 'plugins.generic.plauditPreEndorsement.log.endorsementRemoved.orcidFromAuthor') {
                Repo::endorsement()->delete($endorsement);
            }

            if (!$needCheckMessageWasLoggedToday or !$this->messageWasAlreadyLoggedToday($submissionId, $validationResult)) {
                $submission = Repo::submission()->get($submissionId);
                $this->plugin->writeOnActivityLog($submission->getId(), $validationResult, ['orcid' => $endorsement->getOrcid()]);
            }
        }
    }

    public function validateEndorsementSending($endorsement, $publication): string
    {
        $doi = $publication->getDoi();
        $plauditApiKeySecretSetting = $this->plugin->getSetting($this->contextId, 'plauditAPISecret');
        $encrypter = new APIKeyEncryption();
        $secretKey = $plauditApiKeySecretSetting ? $encrypter->decryptString($plauditApiKeySecretSetting) : null;

        $endorsementOrcid = $endorsement->getOrcid();
        foreach ($publication->getData('authors') as $author) {
            if ($author->getData('orcid') && $author->getData('orcid') == $endorsementOrcid) {
                return 'plugins.generic.plauditPreEndorsement.log.endorsementRemoved.orcidFromAuthor';
            }
        }

        if (empty($doi)) {
            return 'plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.emptyDoi';
        }

        if (!$this->crossrefClient->doiIsIndexed($doi)) {
            return 'plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.doiNotIndexed';
        }

        if (empty($secretKey)) {
            return 'plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.secretKey';
        }

        return 'ok';
    }

    public function sendEndorsementToPlaudit($endorsement, $publication)
    {
        $submission = Repo::submission()->get($publication->getData('submissionId'));
        $this->plugin->writeOnActivityLog(
            $submission->getId(),
            'plugins.generic.plauditPreEndorsement.log.attemptSendingEndorsement',
            [
                'doi' => $publication->getDoi(),
                'orcid' => $endorsement->getOrcid()
            ]
        );

        $plauditClient = new PlauditClient();
        $encrypter = new APIKeyEncryption();

        try {
            $plauditApiKeySecretSetting = $this->plugin->getSetting($this->contextId, 'plauditAPISecret');
            $secretKey = $encrypter->decryptString($plauditApiKeySecretSetting);
            $response = $plauditClient->requestEndorsementCreation($endorsement, $publication, $secretKey);
            $newEndorsementStatus = $plauditClient->getEndorsementStatusByResponse($response, $publication, $endorsement);
        } catch (ClientException $exception) {
            $response = $exception->getResponse();
            $responseCode = $response->getStatusCode();
            $responseBody = print_r($response->getBody()->getContents(), true);

            $this->plugin->writeOnActivityLog(
                $submission->getId(),
                'plugins.generic.plauditPreEndorsement.log.failedSendingEndorsement',
                ['code' => $responseCode, 'body' => $responseBody]
            );
            $newEndorsementStatus = Endorsement::STATUS_COULDNT_COMPLETE;
        }

        $endorsement->setStatus($newEndorsementStatus);
        Repo::endorsement()->edit($endorsement, []);
    }

    public function updateEndorsementNameFromOrcid($endorsement, $orcid)
    {
        $accessToken = $this->orcidClient->getReadPublicAccessToken();
        $orcidRecord = $this->orcidClient->getOrcidRecord($orcid, $accessToken);
        $fullName = $this->orcidClient->getFullNameFromRecord($orcidRecord);

        $endorsement->setName($fullName);

        Repo::endorsement()->edit($endorsement, []);
        return $endorsement;
    }

    public function checkEndorserHasWorksListed($orcid)
    {
        $accessToken = $this->orcidClient->getReadPublicAccessToken();
        $orcidWorks = $this->orcidClient->getOrcidWorks($orcid, $accessToken);

        return $this->orcidClient->recordHasWorks($orcidWorks);
    }

    public function messageWasAlreadyLoggedToday(int $submissionId, string $message): bool
    {
        $submissionLogEntries = Repo::eventLog()->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submissionId])
            ->getMany();
        $today = Core::getCurrentDate();

        foreach ($submissionLogEntries->toArray() as $logEntry) {
            $entryWasLoggedToday = $this->datesAreOnSameDay($logEntry->getDateLogged(), $today);
            if ($entryWasLoggedToday and $logEntry->getMessage() == $message) {
                return true;
            }
        }

        return false;
    }

    public function datesAreOnSameDay(string $dateA, string $dateB): bool
    {
        $datePartA = substr($dateA, 0, 10);
        $datePartB = substr($dateB, 0, 10);

        return $datePartA == $datePartB;
    }
}
