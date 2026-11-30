<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\PasswordPolicy;
use Tests\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testGoodPasswordPasses(): void
    {
        $this->assertSame([], PasswordPolicy::check('Halaman-2026-ok', 'maria', 'maria@example.test'));
        $this->assertSame([], PasswordPolicy::check('kape at pandesal 7am', 'maria', ''), 'a passphrase is fine');
    }

    public function testRulesAreApplied(): void
    {
        $this->assertContains('at least 10', implode(' ', PasswordPolicy::check('Short1x', '', '')));
        $this->assertContains('letter and one number', implode(' ', PasswordPolicy::check('onlylettershere', '', '')));
        $this->assertContains('letter and one number', implode(' ', PasswordPolicy::check('12345678901', '', '')));
        $this->assertContains('username', implode(' ', PasswordPolicy::check('jdelacruz2026!', 'jdelacruz', '')));
        $this->assertContains('email name', implode(' ', PasswordPolicy::check('juan.cruz-2026', 'jc', 'juan.cruz@example.test')));
        $this->assertContains('too common', implode(' ', PasswordPolicy::check('Password123', '', '')));
        $this->assertContains('too common', implode(' ', PasswordPolicy::check('Naturganic2026', '', '')));
        $this->assertContains('72 bytes', implode(' ', PasswordPolicy::check(str_repeat('ab1', 30), '', '')));
        $this->assertContains('repeat', implode(' ', PasswordPolicy::check(str_repeat('1', 12), '', '')));
    }
}
