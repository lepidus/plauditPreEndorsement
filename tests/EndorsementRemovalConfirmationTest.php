<?php

import('plugins.generic.plauditPreEndorsement.PlauditPreEndorsementPlugin');

use PHPUnit\Framework\TestCase;

final class EndorsementRemovalConfirmationTest extends TestCase
{
    public function testRemovalOfEndorsementNotSentToPlauditUsesDefaultConfirmation(): void
    {
        $statusesNotSentToPlaudit = [
            ENDORSEMENT_STATUS_NOT_CONFIRMED,
            ENDORSEMENT_STATUS_CONFIRMED,
            ENDORSEMENT_STATUS_DENIED,
            ENDORSEMENT_STATUS_COULDNT_COMPLETE,
        ];

        foreach ($statusesNotSentToPlaudit as $status) {
            $this->assertSame(
                'plugins.generic.plauditPreEndorsement.removalConfirmationMessage',
                PlauditPreEndorsementPlugin::getRemovalConfirmationMessageKey($status)
            );
        }
    }

    public function testRemovalOfEndorsementSentToPlauditWarnsItRemainsOnPlaudit(): void
    {
        $this->assertSame(
            'plugins.generic.plauditPreEndorsement.confirmRemoveEndorsementSentToPlaudit',
            PlauditPreEndorsementPlugin::getRemovalConfirmationMessageKey(ENDORSEMENT_STATUS_COMPLETED)
        );
    }
}
