<?php

namespace Tests\Unit\Text;

use App\Domain\Text\Addresses;
use PHPUnit\Framework\TestCase;

/**
 * Stage M test 18d: the one address masker (Text\Addresses::mask), used before an invitation email goes to the AI and by
 * Stage C's Calendar\Guests::strip().
 */
class AddressMaskTest extends TestCase
{
    public function test_a_plain_address(): void
    {
        $this->assertSame('Write to [email] today.', Addresses::mask('Write to sam@acme-events.example.test today.'));
    }

    public function test_a_mailto_link_and_angle_brackets(): void
    {
        $this->assertSame('Email [email] or [email].', Addresses::mask('Email mailto:sam@acme-events.example.test or MAILTO:Jo.Bloggs@Acme-Events.example.test.'));
        $this->assertSame('Sam Jones [email], Crew [email]', Addresses::mask('Sam Jones <sam@acme-events.example.test>, Crew < mailto:crew@acme-events.example.test >'));
    }

    public function test_several_on_several_lines(): void
    {
        $text = "From: Acme Events <bookings@acme-events.example.test>\nTo: alex@example.test\nCc: a.b+c@sub.acme.example.test; x_y@acme-events.example.test\n\nSee you there.";

        $this->assertSame("From: Acme Events [email]\nTo: [email]\nCc: [email]; [email]\n\nSee you there.", Addresses::mask($text));
    }

    public function test_kept_addresses_stay_as_written(): void
    {
        $text = "From: Acme Events <bookings@acme-events.example.test>\nTo: alex@example.test, Sam <sam@acme-events.example.test>\nmailto:Bookings@Acme-Events.example.test";

        $this->assertSame("From: Acme Events <bookings@acme-events.example.test>\nTo: [email], Sam [email]\nmailto:Bookings@Acme-Events.example.test",
            Addresses::mask($text, ['BOOKINGS@acme-events.example.test']));
    }

    public function test_text_without_an_address_is_unchanged(): void
    {
        foreach (['', 'PO 4471 for Arena load-in, £1,380.00', 'Twitter @acme_events and 10@20', 'a@b'] as $text) {
            $this->assertSame($text, Addresses::mask($text));
        }
    }
}
