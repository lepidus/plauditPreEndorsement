<?php

namespace APP\plugins\generic\plauditPreEndorsement\tests;

use APP\plugins\generic\plauditPreEndorsement\classes\endorsement\Endorsement;
use APP\plugins\generic\plauditPreEndorsement\controllers\grid\EndorsementGridRow;
use PHPUnit\Framework\TestCase;

class EndorsementGridRowTest extends TestCase
{
    private function createEndorsementWithStatus(?int $status): Endorsement
    {
        $endorsement = new Endorsement();
        $endorsement->setData('status', $status);

        return $endorsement;
    }

    public function testDeletionOfEndorsementNotSentToPlauditUsesDefaultConfirmation(): void
    {
        $statusesNotSentToPlaudit = [
            null,
            Endorsement::STATUS_NOT_CONFIRMED,
            Endorsement::STATUS_CONFIRMED,
            Endorsement::STATUS_DENIED,
            Endorsement::STATUS_COULDNT_COMPLETE,
        ];

        foreach ($statusesNotSentToPlaudit as $status) {
            $this->assertSame(
                'common.confirmDelete',
                EndorsementGridRow::getDeletionConfirmationMessageKey($this->createEndorsementWithStatus($status))
            );
        }
    }

    public function testDeletionOfEndorsementSentToPlauditWarnsItRemainsOnPlaudit(): void
    {
        $this->assertSame(
            'plugins.generic.plauditPreEndorsement.confirmDeleteEndorsementSentToPlaudit',
            EndorsementGridRow::getDeletionConfirmationMessageKey($this->createEndorsementWithStatus(Endorsement::STATUS_COMPLETED))
        );
    }
}
