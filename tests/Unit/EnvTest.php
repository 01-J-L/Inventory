<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Env;
use RuntimeException;
use Tests\TestCase;

final class EnvTest extends TestCase
{
    public function testParsesPlainQuotedAndExportedValues(): void
    {
        $values = Env::parse(<<<'ENV'
            # comment line
            APP_NAME="Naturganic Corpo POS"
            export DB_HOST=127.0.0.1
            SINGLE='raw $value \n kept'
            DB_PASSWORD=  # empty with comment
            ESCAPED="line1\nsays \"hi\""
            TRAILING=value # trailing comment
            ENV);

        $this->assertSame('Naturganic Corpo POS', $values['APP_NAME']);
        $this->assertSame('127.0.0.1', $values['DB_HOST']);
        $this->assertSame('raw $value \n kept', $values['SINGLE']);
        $this->assertSame('', $values['DB_PASSWORD']);
        $this->assertSame("line1\nsays \"hi\"", $values['ESCAPED']);
        $this->assertSame('value', $values['TRAILING']);
    }

    public function testStripsWindowsLineEndingsAndBom(): void
    {
        $values = Env::parse("\xEF\xBB\xBFA=1\r\nB=two\r\n");
        $this->assertSame('1', $values['A']);
        $this->assertSame('two', $values['B']);
    }

    public function testRejectsInvalidLines(): void
    {
        $this->assertThrows(RuntimeException::class, fn () => Env::parse('NOT A VALID LINE'));
        $this->assertThrows(RuntimeException::class, fn () => Env::parse('1BAD=x'));
        $this->assertThrows(RuntimeException::class, fn () => Env::parse('A="unterminated'));
    }

    public function testCastsBooleansAndNull(): void
    {
        putenv('NGC_TEST_TRUE=true');
        putenv('NGC_TEST_FALSE=false');
        putenv('NGC_TEST_NULL=null');
        $this->assertSame(true, Env::get('NGC_TEST_TRUE'));
        $this->assertSame(false, Env::get('NGC_TEST_FALSE'));
        $this->assertSame(null, Env::get('NGC_TEST_NULL', 'default'));
        $this->assertSame('fallback', Env::get('NGC_TEST_MISSING_KEY', 'fallback'));
        putenv('NGC_TEST_TRUE');
        putenv('NGC_TEST_FALSE');
        putenv('NGC_TEST_NULL');
    }
}
