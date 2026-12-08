<?php

namespace Tests\Unit;

use App\Models\User;
use Tests\TestCase;

class UserAvatarTest extends TestCase
{
    private function svg(string $naam): string
    {
        $gebruiker = new User(['name' => $naam]);
        $url = (string) $gebruiker->getFilamentAvatarUrl();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);

        return (string) base64_decode(substr($url, strlen('data:image/svg+xml;base64,')));
    }

    public function test_the_default_avatar_shows_the_initials_and_leaves_the_page_for_nowhere(): void
    {
        $svg = $this->svg('Anna de Vries');

        $this->assertStringContainsString('>AD<', $svg);
        $this->assertStringNotContainsString('http', str_replace('http://www.w3.org/2000/svg', '', $svg));
    }

    public function test_a_single_name_a_blank_name_and_markup_are_handled(): void
    {
        $this->assertStringContainsString('>P<', $this->svg('piet'));
        $this->assertStringContainsString('>?<', $this->svg('   '));
        $this->assertStringNotContainsString('<script', $this->svg('<script>x</script> Y'));
    }
}
