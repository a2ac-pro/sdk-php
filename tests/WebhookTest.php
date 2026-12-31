<?php

declare(strict_types=1);

namespace A2ac\Tests;

use A2ac\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const BODY = '{"id":"evt_1","event":"ping"}';

    private const HEADER = 't=1765372800,v1=dbc4a9a9681527b415f376cf96d4b00ebf49a91a913c7d1aa37d9993933bba45';

    public function testAcceptsTheSignatureWithinTheTolerance(): void
    {
        self::assertTrue(Webhook::verifySignature('whsec_test', self::HEADER, self::BODY, 300, 1765372900));
    }

    public function testRejectsAChangedBodyAWrongSecretAndAnOldTimestamp(): void
    {
        self::assertFalse(Webhook::verifySignature('whsec_test', self::HEADER, self::BODY.' ', 300, 1765372900));
        self::assertFalse(Webhook::verifySignature('whsec_other', self::HEADER, self::BODY, 300, 1765372900));
        self::assertFalse(Webhook::verifySignature('whsec_test', self::HEADER, self::BODY, 300, 1765373200));
        self::assertFalse(Webhook::verifySignature('whsec_test', 'garbage', self::BODY));
    }
}
