<?php

import('classes.handler.Handler');
import('plugins.generic.plauditPreEndorsement.PlauditPreEndorsementPlugin');
import('plugins.generic.plauditPreEndorsement.classes.EndorsementService');
import('plugins.generic.plauditPreEndorsement.classes.OrcidClient');

define('AUTH_SUCCESS', 'success');
define('AUTH_INVALID_TOKEN', 'invalid_token');
define('AUTH_ACCESS_DENIED', 'access_denied');

class PlauditPreEndorsementHandler extends Handler
{
    public const EDITORIAL_ROLES = [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT];
    public const SUBMISSION_OPERATIONS = ['updateEndorser', 'removeEndorsement', 'sendEndorsementManually'];
    public const EDITORIAL_OPERATIONS = ['removeEndorsement', 'sendEndorsementManually'];

    public function authorize($request, &$args, $roleAssignments)
    {
        $operation = $request->getRouter()->getRequestedOp($request);

        if (in_array($operation, self::SUBMISSION_OPERATIONS, true)) {
            $this->addRoleAssignment(array_merge(self::EDITORIAL_ROLES, [ROLE_ID_AUTHOR]), ['updateEndorser']);
            $this->addRoleAssignment(self::EDITORIAL_ROLES, self::EDITORIAL_OPERATIONS);

            import('lib.pkp.classes.security.authorization.SubmissionAccessPolicy');
            $this->addPolicy(new SubmissionAccessPolicy($request, $args, $this->getRoleAssignments()));

            // SubmissionAccessPolicy accepts a sub editor or assistant with any
            // assignment in the submission, including an author assignment; the
            // editorial operations also require an editorial role in the stage
            // (managers are accepted by StageRolePolicy through their context role).
            if (in_array($operation, self::EDITORIAL_OPERATIONS, true)) {
                import('lib.pkp.classes.security.authorization.StageRolePolicy');
                $this->addPolicy(new StageRolePolicy(self::EDITORIAL_ROLES));
            }
        }

        return parent::authorize($request, $args, $roleAssignments);
    }

    private function isValidPostRequest($request): bool
    {
        return $request->isPost() && $request->checkCSRF();
    }

    private function getAuthorizedSubmission()
    {
        return $this->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);
    }

    public function updateEndorser($args, $request)
    {
        if (!$this->isValidPostRequest($request)) {
            return http_response_code(403);
        }

        $plugin = new PlauditPreEndorsementPlugin();
        $endorserName = $request->getUserVar('endorserName');
        $endorserEmail = $request->getUserVar('endorserEmail');

        $submission = $this->getAuthorizedSubmission();
        $publication = $submission->getCurrentPublication();

        $endorsementStatus = $publication->getData('endorsementStatus');
        $endorsementLocked = !is_null($endorsementStatus) && in_array(
            (int) $endorsementStatus,
            [ENDORSEMENT_STATUS_CONFIRMED, ENDORSEMENT_STATUS_COMPLETED, ENDORSEMENT_STATUS_COULDNT_COMPLETE],
            true
        );
        if ($endorsementLocked) {
            return http_response_code(400);
        }

        if (!$plugin->inputIsEmail($endorserEmail)) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['errorMessage' => __('plugins.generic.plauditPreEndorsement.endorsementEmailInvalid')]);
            return;
        }

        if ($this->checkDataIsFromAnyAuthor($publication, 'email', $endorserEmail)) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['errorMessage' => __('plugins.generic.plauditPreEndorsement.endorsementFromAuthor')]);
            return;
        }

        $endorserChanged = ($endorserEmail != $publication->getData('endorserEmail'));

        $publication->setData('endorserName', $endorserName);
        $publication->setData('endorserEmail', $endorserEmail);
        if ($endorserChanged) {
            $publication->unsetData('endorserOrcid');
        }
        $publicationDao = DAORegistry::getDAO('PublicationDAO');
        $publicationDao->updateObject($publication);

        $plugin->sendEmailToEndorser($publication, $endorserChanged);

        return http_response_code(200);
    }

    private function checkDataIsFromAnyAuthor($publication, $dataName, $dataValue): bool
    {
        $authors = $publication->getData('authors');

        foreach ($authors as $author) {
            if ($author->getData($dataName) == $dataValue) {
                return true;
            }
        }

        return false;
    }

    public function removeEndorsement($args, $request)
    {
        if (!$this->isValidPostRequest($request)) {
            return http_response_code(403);
        }

        $submission = $this->getAuthorizedSubmission();
        $publication = $submission->getCurrentPublication();

        $endorsementFields = [
            'endorserName',
            'endorserEmail',
            'endorsementStatus',
            'endorserOrcid',
            'endorserEmailToken',
            'endorserEmailCount'
        ];

        foreach ($endorsementFields as $field) {
            $publication->unsetData($field);
        }

        $publicationDao = DAORegistry::getDAO('PublicationDAO');
        $publicationDao->updateObject($publication);

        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
        $plugin->writeOnActivityLog($submission, 'plugins.generic.plauditPreEndorsement.log.endorsementRemoved');

        return http_response_code(200);
    }

    public function sendEndorsementManually($args, $request)
    {
        if (!$this->isValidPostRequest($request)) {
            return http_response_code(403);
        }

        $submission = $this->getAuthorizedSubmission();
        $publication = $submission->getCurrentPublication();
        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');

        $endorsementStatus = $publication->getData('endorsementStatus');
        $canSendEndorsementManually = $publication->getData('status') === STATUS_PUBLISHED
            && !$plugin->userAccessingIsAuthor($submission)
            && ($endorsementStatus == ENDORSEMENT_STATUS_CONFIRMED || $endorsementStatus == ENDORSEMENT_STATUS_COULDNT_COMPLETE);

        if ($canSendEndorsementManually) {
            $endorsementService = new EndorsementService($request->getContext()->getId(), $plugin);
            $endorsementService->sendEndorsement($publication);
            return http_response_code(200);
        }

        return http_response_code(400);
    }

    public function orcidVerify($args, $request)
    {
        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
        $contextId = $request->getContext()->getId();

        $publication = $this->getRequestedPublication($request->getUserVar('state'));
        $submission = $publication ? DAORegistry::getDAO('SubmissionDAO')->getById($publication->getData('submissionId')) : null;
        if (!self::publicationBelongsToContext($publication, $submission, $contextId)) {
            $this->displayTemplate($request, ['errorType' => 'invalidToken']);
            return;
        }

        $statusAuth = $this->getStatusAuthentication($publication, $request);
        if ($statusAuth == AUTH_INVALID_TOKEN) {
            $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.invalidToken', ['errorType' => 'invalidToken']);
            return;
        } elseif ($statusAuth == AUTH_ACCESS_DENIED) {
            $this->setAccessDeniedEndorsement($publication);
            $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.orcidAccessDenied', ['errorType' => 'denied']);
            return;
        }

        try {
            $code = $request->getUserVar('code');
            $orcidClient = new OrcidClient($plugin, $contextId);
            $orcid = $orcidClient->requestOrcid($code);
        } catch (GuzzleHttp\Exception\RequestException  $exception) {
            $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.orcidRequestError', ['errorType' => 'failure', 'orcidAPIError' => $exception->getMessage()]);
            return;
        } catch (InvalidArgumentException $exception) {
            $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.orcidRequestError', ['errorType' => 'failure']);
            return;
        }

        $isSandBox = $plugin->getSetting($contextId, 'orcidAPIPath') == ENDORSEMENT_ORCID_API_URL_MEMBER_SANDBOX ||
            $plugin->getSetting($contextId, 'orcidAPIPath') == ENDORSEMENT_ORCID_API_URL_PUBLIC_SANDBOX;
        $orcidUri = ($isSandBox ? ENDORSEMENT_ORCID_URL_SANDBOX : ENDORSEMENT_ORCID_URL) . $orcid;

        if (strlen($orcid) > 0) {
            $endorsementService = new EndorsementService($contextId, $plugin);

            if (!$endorsementService->checkEndorserHasWorksListed($orcid)) {
                $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.endorserOrcidWithoutWorks', ['errorType' => 'emptyWorks']);
                $this->sendEndorserOrcidWorksEmail($publication, $request->getContext());
                return;
            }

            if ($this->checkDataIsFromAnyAuthor($publication, 'orcid', $orcidUri)) {
                $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.endorserOrcidFromAuthor', ['errorType' => 'orcidFromAuthor']);
                return;
            }

            $endorsementService->updateEndorserNameFromOrcid($publication, $orcid);

            $this->setConfirmedEndorsementPublication($publication, $orcidUri);
            $this->logMessageAndDisplayTemplate($submission, $request, 'plugins.generic.plauditPreEndorsement.log.endorsementConfirmed', ['orcid' => $orcidUri]);

            if ($publication->getData('status') === STATUS_PUBLISHED) {
                $endorsementService->sendEndorsement($publication);
            }
        }
    }

    private function getRequestedPublication($publicationId)
    {
        if (!is_string($publicationId) || !ctype_digit($publicationId)) {
            return null;
        }

        return DAORegistry::getDAO('PublicationDAO')->getById((int) $publicationId);
    }

    public static function publicationBelongsToContext($publication, $submission, $contextId): bool
    {
        if (!$publication || !$submission) {
            return false;
        }

        return (int) $publication->getData('submissionId') === (int) $submission->getId()
            && (int) $submission->getData('contextId') === (int) $contextId;
    }

    private function logMessageAndDisplayTemplate($submission, $request, string $message, array $data)
    {
        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
        $plugin->writeOnActivityLog($submission, $message, $data);
        $this->displayTemplate($request, $data);
    }

    private function displayTemplate($request, array $data)
    {
        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
        $templatePath = $plugin->getTemplateResource('orcidVerify.tpl');

        $context = $request->getContext();
        $data['contactEmail'] = $context->getData('contactEmail');

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign($data);
        $templateMgr->display($templatePath);
    }

    private function setConfirmedEndorsementPublication($publication, $orcidUri)
    {
        $publication->setData('endorserEmailToken', null);
        $publication->setData('endorserOrcid', $orcidUri);
        $publication->setData('endorsementStatus', ENDORSEMENT_STATUS_CONFIRMED);
        $publicationDao = DAORegistry::getDAO('PublicationDAO');
        $publicationDao->updateObject($publication);
    }

    private function setAccessDeniedEndorsement($publication)
    {
        $publication->setData('endorserEmailToken', null);
        $publication->setData('endorsementStatus', ENDORSEMENT_STATUS_DENIED);
        $publicationDao = DAORegistry::getDAO('PublicationDAO');
        $publicationDao->updateObject($publication);
    }

    private function sendEndorserOrcidWorksEmail($publication, $context)
    {
        $plugin = PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
        $emailTemplate = 'ENDORSER_ORCID_WITHOUT_WORKS';
        $email = $plugin->getMailTemplate($emailTemplate, $context);

        $primaryAuthor = $publication->getPrimaryAuthor();
        if (!isset($primaryAuthor)) {
            $primaryAuthor = $publication->getData('authors')[0];
        }

        $email->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
        $email->setRecipients([['name' => $primaryAuthor->getFullName(), 'email' => $primaryAuthor->getEmail()]]);

        $email->sendWithParams([
            'authorName' => $primaryAuthor->getLocalizedGivenName(),
            'contactEmail' => $context->getData('contactEmail'),
            'endorserName' => htmlspecialchars($publication->getData('endorserName')),
            'preprintTitle' => htmlspecialchars($publication->getLocalizedTitle()),
        ]);
    }

    public function getStatusAuthentication($publication, $request)
    {
        if (!$this->tokenIsValid($publication->getData('endorserEmailToken'), $request->getUserVar('token'))) {
            return AUTH_INVALID_TOKEN;
        } elseif ($request->getUserVar('error') == 'access_denied') {
            return AUTH_ACCESS_DENIED;
        } else {
            return AUTH_SUCCESS;
        }
    }

    private function tokenIsValid($storedToken, $receivedToken): bool
    {
        if (!is_string($storedToken) || $storedToken === '' || !is_string($receivedToken)) {
            return false;
        }

        return hash_equals($storedToken, $receivedToken);
    }
}
