<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Server-side input validation. Never trust the browser's checks.
 *
 *   $v = Validator::make($request->all(), [
 *       'name'          => 'required|string|max:150',
 *       'selling_price' => 'required|decimal:2|min:0',
 *       'email'         => 'nullable|email|unique:users,email',
 *       'role_id'       => 'required|integer|exists:roles,id',
 *   ]);
 *   if ($v->fails()) { ... $v->errors() ... }
 *   $data = $v->validated();   // only the fields that have rules
 *
 * Rules: required, nullable, string, integer, numeric, decimal:N, boolean,
 * email, date (Y-m-d), datetime (Y-m-d H:i[:s]), min:N, max:N, between:A,B,
 * in:a,b,c, regex:/pattern/, alpha_dash, confirmed, same:field,
 * unique:table,column[,ignoreId[,idColumn]], exists:table,column.
 *
 * min/max/between compare the numeric value for integer/numeric/decimal
 * fields and the character count (mb_strlen) for everything else.
 */
final class Validator
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @var array<string, mixed> */
    private array $validated = [];

    private bool $ran = false;

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $rules
     * @param array<string, string> $labels field => human label used in messages
     */
    public function __construct(
        private array $data,
        private array $rules,
        private array $labels = [],
        private ?Database $db = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $rules
     * @param array<string, string> $labels
     */
    public static function make(array $data, array $rules, array $labels = []): self
    {
        return new self($data, $rules, $labels);
    }

    public function fails(): bool
    {
        $this->run();
        return $this->errors !== [];
    }

    public function passes(): bool
    {
        return !$this->fails();
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        $this->run();
        return $this->errors;
    }

    /** @return array<string, mixed> */
    public function validated(): array
    {
        $this->run();
        return $this->validated;
    }

    private function run(): void
    {
        if ($this->ran) {
            return;
        }
        $this->ran = true;

        foreach ($this->rules as $field => $ruleSet) {
            $rules = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $rules = array_values(array_filter(array_map('trim', $rules), static fn ($r) => $r !== ''));
            $value = $this->data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }

            $isEmpty = $value === null || $value === '' || $value === [];
            $nullable = in_array('nullable', $rules, true);
            $required = in_array('required', $rules, true);

            if ($isEmpty) {
                if ($required) {
                    $this->addError($field, ':field is required.');
                } elseif ($nullable || !array_key_exists($field, $this->data)) {
                    if (array_key_exists($field, $this->data)) {
                        $this->validated[$field] = null;
                    }
                }
                continue;
            }

            $numericContext = (bool) array_intersect(
                array_map(static fn ($r) => explode(':', $r, 2)[0], $rules),
                ['integer', 'numeric', 'decimal']
            );

            foreach ($rules as $rule) {
                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
                if ($name === 'required' || $name === 'nullable') {
                    continue;
                }
                $error = $this->check($name, $param, $field, $value, $numericContext);
                if ($error !== null) {
                    $this->addError($field, $error);
                    break; // one message per field is enough for a form
                }
            }

            if (!isset($this->errors[$field])) {
                $this->validated[$field] = $value;
            }
        }
    }

    private function check(string $rule, ?string $param, string $field, mixed $value, bool $numeric): ?string
    {
        switch ($rule) {
            case 'string':
                return is_string($value) ? null : ':field must be text.';

            case 'integer':
                return (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value)))
                    ? null : ':field must be a whole number.';

            case 'numeric':
                return is_numeric($value) ? null : ':field must be a number.';

            case 'decimal':
                $places = (int) ($param ?? 2);
                $pattern = '/^-?\d+(\.\d{1,' . $places . '})?$/';
                return (is_string($value) || is_int($value) || is_float($value)) && preg_match($pattern, (string) $value)
                    ? null : ":field must be a number with at most {$places} decimal places.";

            case 'boolean':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false', 'on', 'off'], true)
                    ? null : ':field must be yes or no.';

            case 'email':
                return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($value) <= 190
                    ? null : ':field must be a valid email address.';

            case 'date':
                return self::isDate((string) $value, 'Y-m-d') ? null : ':field must be a valid date (YYYY-MM-DD).';

            case 'datetime':
                return self::isDate((string) $value, 'Y-m-d H:i:s') || self::isDate((string) $value, 'Y-m-d H:i')
                    || self::isDate((string) $value, 'Y-m-d\TH:i')
                    ? null : ':field must be a valid date and time.';

            case 'min':
                $min = (float) $param;
                return $this->size($value, $numeric) >= $min ? null
                    : ($numeric ? ":field must be at least {$param}." : ":field must be at least {$param} characters.");

            case 'max':
                $max = (float) $param;
                return $this->size($value, $numeric) <= $max ? null
                    : ($numeric ? ":field must not be greater than {$param}." : ":field must not exceed {$param} characters.");

            case 'between':
                [$a, $b] = array_map('floatval', explode(',', (string) $param) + [0, 0]);
                $size = $this->size($value, $numeric);
                return ($size >= $a && $size <= $b) ? null : ":field must be between {$a} and {$b}.";

            case 'in':
                $allowed = explode(',', (string) $param);
                return in_array((string) $value, $allowed, true) ? null : ':field has an invalid value.';

            case 'regex':
                return is_string($value) && preg_match((string) $param, $value) ? null : ':field has an invalid format.';

            case 'alpha_dash':
                return is_string($value) && preg_match('/^[A-Za-z0-9_-]+$/', $value)
                    ? null : ':field may contain only letters, numbers, dashes and underscores.';

            case 'confirmed':
                return ($this->data[$field . '_confirmation'] ?? null) === $value ? null : ':field confirmation does not match.';

            case 'same':
                return ($this->data[(string) $param] ?? null) === $value ? null : ':field must match ' . $this->label((string) $param) . '.';

            case 'unique':
                return $this->unique($value, (string) $param) ? null : ':field has already been taken.';

            case 'exists':
                return $this->exists($value, (string) $param) ? null : 'The selected :field is invalid.';

            default:
                throw new InvalidArgumentException("Unknown validation rule: {$rule}");
        }
    }

    private function size(mixed $value, bool $numeric): float
    {
        if ($numeric && is_numeric($value)) {
            return (float) $value;
        }
        if (is_array($value)) {
            return count($value);
        }
        return mb_strlen((string) $value);
    }

    private static function isDate(string $value, string $format): bool
    {
        $d = DateTimeImmutable::createFromFormat('!' . $format, $value);
        return $d !== false && $d->format($format) === $value;
    }

    private function unique(mixed $value, string $param): bool
    {
        $parts = explode(',', $param);
        $table = Database::identifier($parts[0]);
        $column = Database::identifier($parts[1] ?? 'id');
        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$column} = ?";
        $bind = [$value];
        if (isset($parts[2]) && $parts[2] !== '' && strtolower($parts[2]) !== 'null') {
            $idColumn = Database::identifier($parts[3] ?? 'id');
            $sql .= " AND {$idColumn} <> ?";
            $bind[] = $parts[2];
        }
        return (int) $this->db()->fetchValue($sql, $bind) === 0;
    }

    private function exists(mixed $value, string $param): bool
    {
        $parts = explode(',', $param);
        $table = Database::identifier($parts[0]);
        $column = Database::identifier($parts[1] ?? 'id');
        return (int) $this->db()->fetchValue("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?", [$value]) > 0;
    }

    private function db(): Database
    {
        return $this->db ??= Database::instance();
    }

    private function addError(string $field, string $message): void
    {
        $this->errors[$field][] = str_replace(':field', $this->label($field), $message);
    }

    private function label(string $field): string
    {
        return $this->labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
    }
}
