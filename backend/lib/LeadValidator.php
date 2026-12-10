<?php
/**
 * LeadValidator.php
 *
 * Server-side validation for capture-lead.php, kept in a class so the
 * exact code the endpoint runs is also what the tests run.
 *
 * - Consent counts ONLY if the JSON value is the boolean true. The string
 *   "true"/"false", the number 1, an array, null or a missing field are
 *   all "no consent". (The old (bool) cast treated "false" as consent.)
 * - name, email, company and problem must be strings (or absent). The type
 *   is checked BEFORE trim(), so an array/object/number/bool value gives a
 *   validation error (HTTP 422) instead of a PHP TypeError (HTTP 500).
 */

class LeadValidator {
    const MAX_NAME = 200;
    const MAX_EMAIL = 255;
    const MAX_COMPANY = 500;
    const MAX_PROBLEM = 2000;

    /**
     * @param array $data decoded JSON body
     * @return array ['errors' => string[], 'lead' => [name,email,company,problem], 'consent' => bool]
     */
    public static function validate($data) {
        $errors = [];
        $lead = [];

        foreach (['name' => 'Name', 'email' => 'Email', 'company' => 'Company', 'problem' => 'Problem'] as $key => $label) {
            $value = $data[$key] ?? '';
            if ($value === null) {
                $value = '';
            }
            if (!is_string($value)) {
                $errors[] = "$label must be text";
                $lead[$key] = null; // type error already reported; skip the other checks
                continue;
            }
            $lead[$key] = trim($value);
        }

        if ($lead['name'] !== null) {
            if ($lead['name'] === '') $errors[] = 'Name is required';
            if (strlen($lead['name']) > self::MAX_NAME) $errors[] = 'Name is too long (max ' . self::MAX_NAME . ' chars)';
        }
        if ($lead['email'] !== null) {
            if (!filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required';
            if (strlen($lead['email']) > self::MAX_EMAIL) $errors[] = 'Email is too long';
        }
        if ($lead['company'] !== null && strlen($lead['company']) > self::MAX_COMPANY) {
            $errors[] = 'Company is too long (max ' . self::MAX_COMPANY . ' chars)';
        }
        if ($lead['problem'] !== null && strlen($lead['problem']) > self::MAX_PROBLEM) {
            $errors[] = 'Problem description is too long (max ' . self::MAX_PROBLEM . ' chars)';
        }

        $consent = (($data['consent'] ?? false) === true);
        if (!$consent) {
            $errors[] = 'Consent is required';
        }

        return ['errors' => $errors, 'lead' => $lead, 'consent' => $consent];
    }
}
?>
