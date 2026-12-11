<?php

use APP\plugins\generic\plauditPreEndorsement\classes\endorsement\Endorsement;
use APP\plugins\generic\plauditPreEndorsement\classes\EndorsementService;
use APP\publication\Publication;
use APP\submission\Submission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndorsementChangesTest extends TestCase
{
    public static function endorsementStates(): array
    {
        return [
            'new endorsement' => [null, true, false, true],
            'awaiting endorser' => [Endorsement::STATUS_NOT_CONFIRMED, true, false, true],
            'confirmed' => [Endorsement::STATUS_CONFIRMED, true, false, false],
            'declined' => [Endorsement::STATUS_DENIED, true, false, false],
            'sent' => [Endorsement::STATUS_COMPLETED, true, false, false],
            'sending failed' => [Endorsement::STATUS_COULDNT_COMPLETE, true, false, false],
            'previous publication' => [Endorsement::STATUS_NOT_CONFIRMED, false, false, false],
            'published' => [Endorsement::STATUS_NOT_CONFIRMED, true, true, false],
        ];
    }

    #[DataProvider('endorsementStates')]
    public function testEditingAndDeletionFollowPublicationAndEndorsementState(
        ?int $status,
        bool $isCurrent,
        bool $isPublished,
        bool $canChangeAsAuthor
    ): void {
        $publication = new Publication();
        $publication->setId(1);
        $publication->setData('status', $isPublished ? Submission::STATUS_PUBLISHED : Submission::STATUS_QUEUED);

        $endorsement = new Endorsement();
        $endorsement->setPublicationId($isCurrent ? 1 : 2);
        $endorsement->setData('status', $status);

        self::assertSame($canChangeAsAuthor, EndorsementService::canEdit($endorsement, $publication));
        self::assertSame($canChangeAsAuthor, EndorsementService::canDelete($endorsement, $publication, false));
        self::assertTrue(EndorsementService::canDelete($endorsement, $publication, true));
    }
}
