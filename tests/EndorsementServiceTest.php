<?php

use PKP\tests\DatabaseTestCase;
use APP\submission\Submission;
use APP\publication\Publication;
use PKP\doi\Doi;
use APP\core\Application;
use PKP\core\Core;
use APP\plugins\generic\plauditPreEndorsement\classes\CrossrefClient;
use APP\plugins\generic\plauditPreEndorsement\classes\OrcidClient;
use APP\plugins\generic\plauditPreEndorsement\classes\EndorsementService;
use APP\plugins\generic\plauditPreEndorsement\PlauditPreEndorsementPlugin;
use APP\plugins\generic\plauditPreEndorsement\classes\facades\Repo;
use APP\plugins\generic\plauditPreEndorsement\tests\helpers\TestHelperTrait;
use APP\plugins\generic\plauditPreEndorsement\classes\api\APIKeyEncryption;

final class EndorsementServiceTest extends DatabaseTestCase
{
    use TestHelperTrait;

    private $endorsementService;
    private $contextId = 1;
    private $submissionId;
    private $publication;
    private $plugin;
    private $doi = '10.1234/TestePublication.1234';
    private $secretKey = 'a1b2c3d4-e5f6g7h8';
    private $endorsementName = 'Caio Anjo';
    private $endorsementOrcid = '0010-1010-1101-0001';
    private $endorsementGivenNameOrcid = 'Caio';
    private $endorsementFamilyNameOrcid = 'dos Anjos';
    private $endorsement;

    public function setUp(): void
    {
        parent::setUp();
        $this->addSchemaFile('endorsement');
        $this->publication = $this->createPublication();
        $this->plugin = new PlauditPreEndorsementPlugin();
        $this->endorsementService = new EndorsementService($this->contextId, $this->plugin);
        $this->endorsement = $this->createEndorsement();

        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO');
        $pluginSettingsDao->deleteSetting($this->contextId, $this->plugin->getName(), 'plauditAPISecret');
    }

    public function tearDown(): void
    {
        parent::tearDown();
        $submission = Repo::submission()->get($this->submissionId);
        Repo::submission()->delete($submission);

        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO');
        $pluginSettingsDao->deleteSetting($this->contextId, $this->plugin->getName(), 'plauditAPISecret');
    }

    protected function getAffectedTables(): array
    {
        return ['event_log', 'event_log_settings', 'endorsements'];
    }

    private function createEndorsement()
    {
        $params = [
            'publicationId' => $this->publication->getId(),
            'contextId' => $this->contextId,
            'name' => 'Dummy',
            'email' => 'dummy@mailinator.com.br',
            'orcid' => 'https://orcid.org/' . $this->endorsementOrcid,
        ];
        $endorsement = Repo::endorsement()->newDataObject($params);
        $endorsementId = Repo::endorsement()->add($endorsement);
        $endorsement->setId($endorsementId);

        return $endorsement;
    }

    private function createPublication(): Publication
    {
        $context = DAORegistry::getDAO('ServerDAO')->getById($this->contextId);

        $submission = new Submission();
        $submission->setData('contextId', $this->contextId);

        $publication = new Publication();

        $this->submissionId = Repo::submission()->add($submission, $publication, $context);

        $submission = Repo::submission()->get($this->submissionId);
        $publication = $submission->getCurrentPublication();

        $author = new Author();
        $author->setData('orcid', 'https://orcid.org/' . $this->endorsementOrcid);
        $publication->setData('authors', [$author]);

        return $publication;
    }

    private function getMockCrossrefClient(bool $isIndexed): CrossrefClient
    {
        $mockCrossrefClient = $this->createMock(CrossrefClient::class);
        $mockCrossrefClient->method('doiIsIndexed')->willReturnMap([
            [$this->doi, $isIndexed]
        ]);

        return $mockCrossrefClient;
    }

    private function getMockOrcidClient()
    {
        $fictionalAccessToken = 'kjh-adf-fictional-1362m';
        $mockRecordResponse = [
            'person' => [
                'last-modified-date' => '',
                'name' => [
                    'created-date' => [
                        'value' => 1666816304613
                    ],
                    'last-modified-date' => [
                        'value' => 1666816304613
                    ],
                    'given-names' => [
                        'value' => $this->endorsementGivenNameOrcid
                    ],
                    'family-name' => [
                        'value' => $this->endorsementFamilyNameOrcid
                    ],
                    'credit-name' => '',
                    'source' => '',
                    'visibility' => 'public',
                    'path' => $this->endorsementOrcid
                ]
            ]
        ];
        $mockWorksResponse = [
            'last-modified-date' => [
                'value' => 1710359793007
            ],
            'group' => [
                [
                    'last-modified-date' => [
                        'value' => 1710359793007
                    ],
                    'external-ids' => [],
                    'work-summary' => []
                ]
            ],
            'path' => '/0010-1010-1101-0001/works'
        ];

        $mockOrcidClient = $this->createMock(OrcidClient::class);
        $mockOrcidClient->method('getReadPublicAccessToken')->willReturn($fictionalAccessToken);
        $mockOrcidClient->method('getOrcidRecord')->willReturnMap([
            [$this->endorsementOrcid, $fictionalAccessToken, $mockRecordResponse]
        ]);
        $mockOrcidClient->method('getOrcidWorks')->willReturnMap([
            [$this->endorsementOrcid, $fictionalAccessToken, $mockWorksResponse]
        ]);
        $mockOrcidClient->method('getFullNameFromRecord')->willReturnMap([
            [$mockRecordResponse, $this->endorsementGivenNameOrcid . ' ' . $this->endorsementFamilyNameOrcid]
        ]);
        $mockOrcidClient->method('recordHasWorks')->willReturnMap([
            [$mockWorksResponse, true]
        ]);

        return $mockOrcidClient;
    }

    private function createEventLog(string $date, string $message)
    {
        $eventLog = Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $this->submissionId,
            'message' => $message,
            'isTranslated' => false,
            'dateLogged' => $date,
        ]);

        Repo::eventLog()->add($eventLog);
    }

    public function testValidateEndorsementSending(): void
    {
        $validateResult = $this->endorsementService->validateEndorsementSending($this->endorsement, $this->publication);
        $this->assertEquals('plugins.generic.plauditPreEndorsement.log.endorsementRemoved.orcidFromAuthor', $validateResult);

        $this->endorsement->setOrcid('https://orcid.org/9999-8888-7777-6666');
        $validateResult = $this->endorsementService->validateEndorsementSending($this->endorsement, $this->publication);
        $this->assertEquals('plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.emptyDoi', $validateResult);

        $doiObject = new Doi();
        $doiObject->setData('doi', $this->doi);
        $this->publication->setData('doiObject', $doiObject);
        $this->endorsementService->setCrossrefClient($this->getMockCrossrefClient(false));
        $validateResult = $this->endorsementService->validateEndorsementSending($this->endorsement, $this->publication);
        $this->assertEquals('plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.doiNotIndexed', $validateResult);

        $this->endorsementService->setCrossrefClient($this->getMockCrossrefClient(true));
        $validateResult = $this->endorsementService->validateEndorsementSending($this->endorsement, $this->publication);
        $this->assertEquals('plugins.generic.plauditPreEndorsement.log.failedEndorsementSending.secretKey', $validateResult);

        $encrypter = new APIKeyEncryption();
        $secretKey = $encrypter->encryptString($this->secretKey);
        $this->plugin->updateSetting($this->contextId, 'plauditAPISecret', $secretKey);
        $validateResult = $this->endorsementService->validateEndorsementSending($this->endorsement, $this->publication);
        $this->assertEquals('ok', $validateResult);
    }

    public function testUpdateEndorsementName(): void
    {
        $mockOrcidClient = $this->getMockOrcidClient();
        $this->endorsementService->setOrcidClient($mockOrcidClient);

        $newEndorsement = $this->endorsementService->updateEndorsementNameFromOrcid($this->endorsement, $this->endorsementOrcid);
        $expectedNewName = $this->endorsementGivenNameOrcid . ' ' . $this->endorsementFamilyNameOrcid;

        $this->assertEquals($expectedNewName, $newEndorsement->getName());
    }

    public function testCheckEndorserHasWorksListed(): void
    {
        $mockOrcidClient = $this->getMockOrcidClient();
        $this->endorsementService->setOrcidClient($mockOrcidClient);

        $hasWorks = $this->endorsementService->checkEndorserHasWorksListed($this->endorsementOrcid);
        $this->assertTrue($hasWorks);
    }

    public function testMessageWasAlreadyLoggedToday(): void
    {
        $today = Core::getCurrentDate();
        $message = 'common.ok';

        $alreadyLoggedToday = $this->endorsementService->messageWasAlreadyLoggedToday($this->submissionId, $message);
        $this->assertFalse($alreadyLoggedToday);

        $this->createEventLog($today, $message);
        $alreadyLoggedToday = $this->endorsementService->messageWasAlreadyLoggedToday($this->submissionId, $message);
        $this->assertTrue($alreadyLoggedToday);
    }

    public function testDatesAreOnSameDay(): void
    {
        $dateA = '2023-09-01 15:15:00';
        $dateB = '2023-09-01 03:00:00';
        $dateC = '2023-08-31 21:00:00';

        $this->assertTrue($this->endorsementService->datesAreOnSameDay($dateA, $dateB));
        $this->assertFalse($this->endorsementService->datesAreOnSameDay($dateA, $dateC));
        $this->assertFalse($this->endorsementService->datesAreOnSameDay($dateB, $dateC));
    }
}
