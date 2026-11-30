<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Validator;
use InvalidArgumentException;
use Tests\TestCase;

final class ValidatorTest extends TestCase
{
    public function testValidDataPassesAndReturnsOnlyRuledFields(): void
    {
        $v = Validator::make(
            ['name' => '  FULVATEMAX (1 LITER) ', 'price' => '450.50', 'qty' => '12', 'role' => 'admin'],
            ['name' => 'required|string|max:150', 'price' => 'required|decimal:2|min:0', 'qty' => 'required|integer|min:1']
        );
        $this->assertTrue($v->passes());
        $this->assertSame(['name' => 'FULVATEMAX (1 LITER)', 'price' => '450.50', 'qty' => '12'], $v->validated());
    }

    public function testRequiredAndLabels(): void
    {
        $v = Validator::make(['name' => '   '], ['name' => 'required'], ['name' => 'Product name']);
        $this->assertSame(['name' => ['Product name is required.']], $v->errors());
    }

    public function testNumericMinMaxCompareValuesNotLength(): void
    {
        $this->assertTrue(Validator::make(['qty' => '0'], ['qty' => 'integer|min:1'])->fails(), '0 < 1');
        $this->assertTrue(Validator::make(['qty' => '100'], ['qty' => 'integer|max:99'])->fails(), '100 > 99');
        $this->assertTrue(Validator::make(['qty' => '5'], ['qty' => 'integer|between:1,10'])->passes());
    }

    public function testStringMaxCountsCharactersIncludingMultibyte(): void
    {
        $this->assertTrue(Validator::make(['n' => 'Peña'], ['n' => 'string|max:4'])->passes(), 'ñ counts as one');
        $this->assertTrue(Validator::make(['n' => 'Peñas'], ['n' => 'string|max:4'])->fails());
    }

    public function testDecimalPlacesAreEnforced(): void
    {
        $this->assertTrue(Validator::make(['a' => '10.999'], ['a' => 'decimal:2'])->fails());
        $this->assertTrue(Validator::make(['a' => '-14200'], ['a' => 'decimal:2'])->passes());
        $this->assertTrue(Validator::make(['a' => '1e3'], ['a' => 'decimal:2'])->fails(), 'scientific notation refused');
    }

    public function testDatesMustBeRealCalendarDates(): void
    {
        $this->assertTrue(Validator::make(['d' => '2026-03-05'], ['d' => 'date'])->passes());
        $this->assertTrue(Validator::make(['d' => '2026-02-30'], ['d' => 'date'])->fails());
        $this->assertTrue(Validator::make(['d' => '03/05/2026'], ['d' => 'date'])->fails());
    }

    public function testEmailInConfirmedAndAlphaDash(): void
    {
        $this->assertTrue(Validator::make(['e' => 'not-an-email'], ['e' => 'email'])->fails());
        $this->assertTrue(Validator::make(['m' => 'Bitcoin'], ['m' => 'in:Cash,GCash,Bank Transfer'])->fails());
        $this->assertTrue(Validator::make(['m' => 'GCash'], ['m' => 'in:Cash,GCash,Bank Transfer'])->passes());
        $this->assertTrue(Validator::make(['password' => 'abc12345', 'password_confirmation' => 'abc1234'], ['password' => 'confirmed'])->fails());
        $this->assertTrue(Validator::make(['u' => "admin'; DROP"], ['u' => 'alpha_dash'])->fails());
    }

    public function testNullableOptionalFieldsAreAllowed(): void
    {
        $v = Validator::make(['barcode' => ''], ['barcode' => 'nullable|string|max:64', 'remarks' => 'nullable|string']);
        $this->assertTrue($v->passes());
        $this->assertSame(['barcode' => null], $v->validated());
    }

    public function testNonStringInputForStringRuleFails(): void
    {
        $this->assertTrue(Validator::make(['name' => ['array', 'injection']], ['name' => 'required|string'])->fails());
    }

    public function testUnknownRuleIsAProgrammingError(): void
    {
        $this->assertThrows(InvalidArgumentException::class, fn () => Validator::make(['a' => 'x'], ['a' => 'frobnicate'])->fails());
    }
}
