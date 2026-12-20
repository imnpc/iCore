<?php

namespace Tests\Feature\Security;

use Overtrue\EasySms\Exceptions\InvalidArgumentException;
use Tests\TestCase;

class HelperSecurityTest extends TestCase
{
    public function test_create_no_rejects_invalid_field_name(): void
    {
        $this->assertFalse(createNO('User', 'email OR 1=1'));
    }

    public function test_create_no_rejects_invalid_model_name(): void
    {
        $this->assertFalse(createNO('../User', 'email'));
    }

    public function test_send_sms_rejects_mobile_with_injection_characters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        send_sms('123&amount=1', 123456);
    }
}
