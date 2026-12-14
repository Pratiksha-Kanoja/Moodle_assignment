<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRow;

/**
 * Turns a raw CSV row into an EnrolmentRecord or a list of problems.
 *
 * Every problem in the row is reported, but the row gets a single reason
 * code: the first in the order missing_field, invalid_email, bad_date,
 * ends_before_start (the order the brief lists them).
 */
final class RowValidator
{
    private const REQUIRED = [
        'email' => 'email',
        'first_name' => 'first name',
        'last_name' => 'last name',
        'course_code' => 'course code',
        'role' => 'role',
        'starts_at' => 'start date',
        'ends_at' => 'end date',
        'status' => 'status',
        'source_updated_at' => 'source updated date',
    ];

    public function __construct(private readonly LocalDateTimeParser $dates)
    {
    }

    public function validate(CsvRow $row): ValidationResult
    {
        /** @var array<string, list<string>> $problems reason value => messages */
        $problems = [];
        $add = static function (Reason $reason, string $message) use (&$problems): void {
            $problems[$reason->value][] = $message;
        };

        if ($row->hasExtraValues) {
            $add(Reason::MissingField, sprintf(
                'row has %d fields but the header has %d; a value probably contains an unquoted delimiter',
                $row->fieldCount,
                $row->headerFieldCount,
            ));
        }

        $values = [];
        foreach (self::REQUIRED as $column => $label) {
            $values[$column] = Normaliser::text($row->get($column));
            if ($values[$column] === '') {
                $add(Reason::MissingField, "{$label} is empty");
            }
        }

        $email = Normaliser::email($row->get('email'));
        if ($email !== '' && !self::isValidEmail($email)) {
            $add(Reason::InvalidEmail, "\"{$values['email']}\" is not a valid email address");
        }

        $role = null;
        if ($values['role'] !== '') {
            $role = Role::tryFrom(Normaliser::keyword($values['role']));
            if ($role === null) {
                $add(Reason::MissingField, "role \"{$values['role']}\" is not one of student, teacher, assistant");
            }
        }
        $status = null;
        if ($values['status'] !== '') {
            $status = Status::tryFrom(Normaliser::keyword($values['status']));
            if ($status === null) {
                $add(Reason::MissingField, "status \"{$values['status']}\" is not one of active, suspended");
            }
        }

        $dates = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $column) {
            if ($values[$column] === '') {
                continue;
            }
            $parsed = $this->dates->parse($values[$column]);
            if (is_string($parsed)) {
                $add(Reason::BadDate, "{$column}: {$parsed}");
            } else {
                $dates[$column] = $parsed;
            }
        }
        if (isset($dates['starts_at'], $dates['ends_at']) && $dates['ends_at'] < $dates['starts_at']) {
            $add(Reason::EndsBeforeStart, "ends_at {$values['ends_at']} is before starts_at {$values['starts_at']}");
        }

        $firstName = Normaliser::displayName($row->get('first_name'));
        $lastName = Normaliser::displayName($row->get('last_name'));
        $courseCode = Normaliser::courseCode($row->get('course_code'));

        if ($problems !== []) {
            foreach ([Reason::MissingField, Reason::InvalidEmail, Reason::BadDate, Reason::EndsBeforeStart] as $reason) {
                if (isset($problems[$reason->value])) {
                    $messages = array_merge(...array_values($problems));
                    // Keep the key when we can: an invalid row still tells us
                    // the file mentions this enrolment (see Importer removals).
                    $key = ($email !== '' && $courseCode !== '' && !isset($problems[Reason::InvalidEmail->value]))
                        ? EnrolmentRecord::makeKey($email, $courseCode)
                        : null;
                    return ValidationResult::invalid($reason, $messages, $key);
                }
            }
        }

        assert($role !== null && $status !== null);
        return ValidationResult::valid(new EnrolmentRecord(
            $row->line,
            $email,
            $firstName,
            $lastName,
            $courseCode,
            $role,
            $dates['starts_at'],
            $dates['ends_at'],
            $status,
            $dates['source_updated_at'],
        ));
    }

    private static function isValidEmail(string $email): bool
    {
        if (strlen($email) > 254 || substr_count($email, '@') !== 1) {
            return false;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            return false;
        }
        // Require a dot in the domain: "jane@localhost" is not a deliverable SIS address.
        $domain = substr($email, strpos($email, '@') + 1);
        return str_contains($domain, '.');
    }
}
