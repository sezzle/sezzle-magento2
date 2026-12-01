<?php
/*
 * @category    Sezzle
 * @package     Sezzle_Sezzlepay
 * @copyright   Copyright (c) Sezzle (https://www.sezzle.com/)
 */

namespace Sezzle\Sezzlepay\Helper;

use Magento\Quote\Model\Quote\Address;

/**
 * Class Action
 */
class Util
{
    /**
     * Money format
     */
    const MONEY_FORMAT = "%.2f";

    /**
     * Address fields holding shopper entered data
     *
     * Country is left out on purpose. Magento pre-selects the store default country
     * on every address form, so an untouched address always carries one.
     */
    const ADDRESS_DATA_FIELDS = [
        "firstname",
        "lastname",
        "company",
        "street",
        "city",
        "region",
        "region_id",
        "postcode",
        "telephone",
        "vat_id"
    ];

    /**
     * Placeholder written in place of a redacted value
     */
    const REDACTED = "***REDACTED***";

    /**
     * Written when redaction itself could not complete
     *
     * Distinct from REDACTED so a support engineer reading the log can tell "a credential was
     * removed here" apart from "this line could not be processed, so all of it was dropped".
     */
    const REDACTION_FAILED = "***REDACTED*** (redaction failed)";


    /**
     * Key endings whose values must never reach the log file
     *
     * Each entry is the word sequence a credential key ends with. Matched as a suffix rather
     * than as an exact name: the private key and the bearer token are the merchant's
     * credentials for the Sezzle API - anyone holding them can transact as the merchant - and
     * an exact-match list puts the burden back on every call site to spell the field exactly
     * as this list does. Suffix matching covers privateKey, merchant_token and the x-api-key
     * header without that dependency.
     *
     * Matched on whole words (see keyTails()), so "token" catches merchant_token but not
     * sezzle_tokenize_status, which is a diagnostic value support needs to be able to read.
     *
     * Unlike the other two lists, a credential key holding an object is walked into rather
     * than dropped whole. Sezzle's "authorization" and "token" objects carry the approval flag
     * and expiry support reads, next to the one leaf that is actually secret.
     */
    const SENSITIVE_KEY_SUFFIXES = [
        ["private", "key"],
        ["token"],
        ["access", "token"],
        ["refresh", "token"],
        ["authorization"],
        ["password"],
        ["secret"],
        ["api", "key"]
    ];

    /**
     * Key endings whose values identify a shopper
     *
     * Same word-list shape and matching as SENSITIVE_KEY_SUFFIXES. Held separately because the
     * reason differs: these are not merchant credentials but shopper PII (name, contact
     * details, date of birth, address), which the Sezzle session request carries in its
     * customer block and which customer and order responses echo back. None of it is needed to
     * diagnose a checkout - the quote, order and Sezzle UUIDs that stay readable are enough to
     * find the shopper in the right system.
     *
     * "address" and "addresses" drop a whole billing_address, shipping_address or address list
     * at once, nested region object included, and with it the address "name" and "company"
     * fields. A bare "name" is deliberately not listed: outside an address it names a cart
     * item, which support does read. "state" and "region" are left out for the same reason:
     * outside an address they are order state.
     */
    const PII_KEY_SUFFIXES = [
        ["email"],
        ["first", "name"],
        ["last", "name"],
        ["middle", "name"],
        ["full", "name"],
        ["customer", "name"],
        ["billing", "name"],
        ["shipping", "name"],
        ["phone"],
        ["phone", "number"],
        ["telephone"],
        ["mobile"],
        ["fax"],
        ["dob"],
        ["date", "of", "birth"],
        ["birth", "date"],
        ["birthday"],
        ["gender"],
        ["street"],
        ["street", "1"],
        ["street", "2"],
        ["street", "3"],
        ["line", "1"],
        ["line", "2"],
        ["line", "3"],
        ["address"],
        ["addresses"],
        ["address", "1"],
        ["address", "2"],
        ["city"],
        ["postcode"],
        ["postal"],
        ["postal", "code"],
        ["zip"],
        ["zip", "code"],
        ["ip"],
        ["ssn"],
        ["taxvat"],
        ["vat", "id"]
    ];

    /**
     * Key endings for Magento session identifiers
     *
     * A Magento session ID in a log file is enough to take over the shopper's session, cart and
     * account, so it is treated as a credential.
     */
    const SESSION_KEY_SUFFIXES = [
        ["session", "id"],
        ["sess", "id"],
        ["php", "sess", "id"],
        ["cookie"]
    ];

    /**
     * Keys that stay readable however they are spelled
     *
     * Public key is already handed to the browser by the checkout config provider, so it is
     * not a secret, and keeping it readable is what lets support tell which merchant account
     * a log line belongs to. A Sezzle checkout session ID identifies a Sezzle checkout, not a
     * Magento session, and is how support finds it on the Sezzle side. Listed explicitly so
     * that adding a suffix later cannot silently blind diagnostics.
     *
     * Compared against the whole key with every separator removed, lower case.
     */
    const NEVER_REDACT_KEYS = [
        "publickey",
        "checkoutsessionid"
    ];

    /**
     * Matches an email address anywhere in free text
     *
     * Key matching only reaches structured payloads. Exception messages are logged as plain
     * strings, and Magento's own validation messages quote the address they rejected.
     *
     * Written to stay linear on long runs of local-part characters: the lookbehind stops a
     * match starting part way through a run, and the local part is possessive and capped at
     * the RFC's 64 characters, so a run with no "@" after it is given up after one attempt.
     * The local part takes bytes above 0x7F (so a UTF-8 "é" is part of it rather than a place
     * to start) and a JSON "é" escape. A JSON escape directly in front of the address,
     * such as the "\n" in "Bad:\njane@example.com", is captured in group 1 and written back,
     * so serialized text stays valid JSON. "%40" is a URL-encoded "@".
     */
    const EMAIL_PATTERN = '/(?<![A-Za-z0-9._%+\-\\\\\x80-\xFF])(\\\\(?:[nrtbf\/]|u[0-9a-fA-F]{4}))?'
        . '(?:[A-Za-z0-9._+\-\x80-\xFF]|%(?!40)|\\\\u[0-9a-fA-F]{4}){1,64}+'
        . '(?:@|%40)[A-Za-z0-9\-\x80-\xFF]++(?:\.[A-Za-z0-9\-\x80-\xFF]++)++/';

    /**
     * Matches a North American phone number written with separators anywhere in free text
     *
     * Separators are required so order numbers, amounts and timestamps are left alone.
     */
    const PHONE_PATTERN = '/(?<![\w\-+])(?:\+?1[\s.\-]?)?\(?\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}(?![\w\-])/';

    /**
     * Matches a session cookie written out as name=value, as a request dump or an exception
     * message carrying a Cookie header does. "frontend" is Magento's storefront session cookie.
     */
    const SESSION_COOKIE_PATTERN = '/\b((?:PHPSESSID|frontend|session_?id)=)[^;&\s"\\\\]++/i';

    /**
     * Matches a line Monolog wrote for this module
     *
     * Group 1 is the timestamp, channel and level, group 2 the session reference that
     * logSezzleActions() puts in front of every message, group 3 the message, and group 4
     * Monolog's empty context and extra. The channel is "sezzle" today; older versions wrote
     * "sezzlepay".
     */
    const LOG_LINE_PATTERN = '/^(\[[^\]]*\] sezzle(?:pay)?\.[A-Z]+: )(\S*) (.*?)( \[\] \[\])?$/s';

    /**
     * What a session reference looks like once it has been through sessionReference()
     */
    const SESSION_REFERENCE_PATTERN = '/^(?:[0-9a-f]{12}|-)$/';

    /**
     * How far to walk into a nested log payload before giving up
     *
     * Log payloads are shallow in practice. The cap only exists so a pathological
     * structure cannot exhaust the stack on the order-failure path, where logging runs
     * ahead of the authorization release and must not throw.
     */
    const MAX_REDACTION_DEPTH = 10;

    /**
     * What isSensitiveKey() found a key to be
     */
    private const KEY_CREDENTIAL = 'credential';
    private const KEY_PERSONAL = 'personal';

    /**
     * Joined key endings mapped to their kind, built once
     *
     * @var array<string, string>|null
     */
    private static $suffixKinds;

    /**
     * Strip merchant credentials, session IDs and shopper PII out of a log payload
     *
     * Merchants routinely send var/log/sezzlepay.log to support when checkout breaks, so
     * anything written here should be assumed to travel by email. Redaction lives at the
     * log sink rather than at each call site because there are dozens of call sites and
     * one that forgets is a leaked credential.
     *
     * A true, false or null value is kept whatever its key: it can carry neither a secret nor
     * PII, and flags such as send_email or is_guest_email are what support reads.
     *
     * @param array $data
     * @param int $depth
     * @return array
     */
    public static function redactSensitive(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_REDACTION_DEPTH) {
            // Keyed rather than a bare list so the serialized payload still reads as an object
            // and the reader can see that something was dropped here, rather than that the
            // structure changed shape underneath them.
            return ['*' => self::REDACTED];
        }

        $redacted = [];
        foreach ($data as $key => $value) {
            if (is_bool($value) || $value === null) {
                $redacted[$key] = $value;
                continue;
            }

            $kind = is_string($key) ? self::sensitiveKind($key) : null;
            if ($kind === self::KEY_PERSONAL || ($kind === self::KEY_CREDENTIAL && !is_array($value))) {
                $redacted[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $redacted[$key] = self::redactSensitive($value, $depth + 1);
                continue;
            }

            $redacted[$key] = is_string($value) ? self::redactSensitiveText($value, $depth + 1) : $value;
        }

        return $redacted;
    }

    /**
     * What kind of sensitive value this key names, if any
     *
     * The one place both matchers decide on a key, so the array walk and the text matcher
     * cannot drift apart. The key is split into words - on punctuation, camelCase and
     * letter/digit boundaries - and each run of trailing words is joined and looked up. So
     * private_key, privateKey and X-Private-Key all end in "privatekey", billing_city ends in
     * "city" and capacity does not, and street2 ends in "street2".
     *
     * An ending of five or more letters also matches part way into a word, so a key run
     * together in lower case (customeremail, xapikey, billingaddress) is still caught. The
     * short endings - city, zip, dob, ip - are the ones that collide with ordinary words
     * (capacity, gzip), so they need a word boundary in front.
     *
     * The allowlist is checked first so an explicitly readable key cannot be caught by a later
     * addition to the lists.
     *
     * @param string $key
     * @return string|null
     */
    private static function sensitiveKind(string $key): ?string
    {
        $tails = self::keyTails($key);
        if ($tails === [] || in_array(end($tails), self::NEVER_REDACT_KEYS, true)) {
            return null;
        }

        $whole = end($tails);
        $found = null;
        foreach (self::suffixKinds() as $suffix => $kind) {
            $matches = in_array((string)$suffix, $tails, true)
                || (strlen((string)$suffix) >= 5 && str_ends_with($whole, (string)$suffix));
            if ($matches) {
                // Personal wins over credential: an object under it is dropped whole.
                if ($kind === self::KEY_PERSONAL) {
                    return self::KEY_PERSONAL;
                }
                $found = $kind;
            }
        }

        return $found;
    }

    /**
     * Every run of trailing words in a key, joined and lower case, shortest first
     *
     * @param string $key
     * @return string[]
     */
    private static function keyTails(string $key): array
    {
        // A character loop rather than preg_*: a pattern that gave up here would return no
        // words, and a key with no words is a key nothing is redacted under.
        $words = [];
        $word = '';
        $previous = '';
        foreach (str_split($key) as $char) {
            if (!ctype_alnum($char)) {
                $words[] = $word;
                $word = $previous = '';
                continue;
            }

            if ($word !== '' && ((ctype_lower($previous) && ctype_upper($char))
                    || (ctype_alpha($previous) && ctype_digit($char))
                    || (ctype_digit($previous) && ctype_alpha($char)))) {
                $words[] = $word;
                $word = '';
            }

            $word .= strtolower($char);
            $previous = $char;
        }
        $words[] = $word;
        $words = array_values(array_filter($words, 'strlen'));

        $tails = [];
        $tail = '';
        for ($i = count($words) - 1; $i >= 0; $i--) {
            $tail = $words[$i] . $tail;
            $tails[] = $tail;
        }

        return $tails;
    }

    /**
     * Each list's entries joined into the form keyTails() produces
     *
     * @return array<string, string>
     */
    private static function suffixKinds(): array
    {
        if (self::$suffixKinds === null) {
            self::$suffixKinds = [];
            foreach (self::SENSITIVE_KEY_SUFFIXES as $words) {
                self::$suffixKinds[implode('', $words)] = self::KEY_CREDENTIAL;
            }
            foreach (array_merge(self::SESSION_KEY_SUFFIXES, self::PII_KEY_SUFFIXES) as $words) {
                self::$suffixKinds[implode('', $words)] = self::KEY_PERSONAL;
            }
        }

        return self::$suffixKinds;
    }

    /**
     * Strip credentials, session IDs and shopper PII out of a string
     *
     * Some values reach the log as raw JSON rather than as an array - the gateway client logs
     * the response body exactly as curl returned it - so key matching alone would walk
     * straight past them. A string that is a JSON document is decoded, put through the same
     * array walk as everything else, and encoded again; a JSON string inside it gets the same
     * treatment on the way down, however deeply it is escaped. Decoding rather than matching
     * is what keeps a "}" or "]" inside a value, or an address with a nested region, from
     * ending a match early.
     *
     * Anything else - exception messages, a truncated body, an HTML error page - goes through
     * redactUnstructuredText().
     *
     * @param string $text
     * @param int $depth
     * @return string
     */
    public static function redactSensitiveText(string $text, int $depth = 0): string
    {
        $decoded = self::decodeJsonDocument($text);
        if ($decoded !== null && $depth < self::MAX_REDACTION_DEPTH) {
            $encoded = json_encode(
                self::redactSensitive($decoded, $depth + 1),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($encoded !== false) {
                return $encoded;
            }
        }

        return self::redactUnstructuredText($text);
    }

    /**
     * Redact one line of the Sezzle log file as it sits on disk
     *
     * Used on the way out of the file - the cron upload and the admin download - because the
     * file can hold lines an earlier version of this module wrote with credentials, shopper
     * data and the raw session ID in clear. On a line this module wrote, a raw session ID in
     * front of the message is replaced with the reference sessionReference() would have
     * written for it, so old and new lines of one checkout still group together.
     *
     * @param string $line
     * @return string
     */
    public static function redactLogLine(string $line): string
    {
        if (!preg_match(self::LOG_LINE_PATTERN, $line, $parts)) {
            return self::redactSensitiveText($line);
        }

        $reference = $parts[2];
        if ($reference !== '' && !preg_match(self::SESSION_REFERENCE_PATTERN, $reference)) {
            $reference = self::sessionReference($reference);
        }

        return $parts[1] . $reference . ' ' . self::redactSensitiveText($parts[3]) . ($parts[4] ?? '');
    }

    /**
     * Redact a whole log file, line by line
     *
     * Line by line so one line that cannot be processed only costs that line rather than the
     * whole file.
     *
     * @param string $contents
     * @return string
     */
    public static function redactLogContents(string $contents): string
    {
        return implode("\n", array_map([self::class, 'redactLogLine'], explode("\n", $contents)));
    }

    /**
     * A stable, non-reversible stand-in for a shopper's session ID
     *
     * Log lines are prefixed with this so the lines of one checkout can still be grouped
     * together. The raw session ID used to be written instead, and anyone holding the log could
     * replay it as the shopper's session cookie.
     *
     * @param string $sessionId
     * @return string
     */
    public static function sessionReference(string $sessionId): string
    {
        if ($sessionId === '') {
            return '-';
        }

        return substr(hash('sha256', $sessionId), 0, 12);
    }

    /**
     * Decode a string that is, in its entirety, a JSON object or array
     *
     * @param string $text
     * @return array|null
     */
    private static function decodeJsonDocument(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return null;
        }

        $decoded = json_decode($trimmed, true, 512, JSON_BIGINT_AS_STRING);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Strip what can be found in text that is not a JSON document
     *
     * Key/value pairs are found by pattern, and each key is judged by the same sensitiveKind()
     * as the array walk. A pair under an ordinary key is not skipped but searched in turn, so a
     * credential inside a JSON string inside a JSON string is still reached, however many
     * levels of escaping deep. Then emails, session cookies and phone numbers are removed from
     * whatever free text is left.
     *
     * Returns REDACTION_FAILED rather than the input when a pattern gives up, which
     * preg_replace_callback() does past pcre.backtrack_limit or when it exhausts the JIT stack.
     * Dropping the line is the safe direction - an unredacted credential is worse than a
     * missing log entry - but it says so, rather than writing a blank line the reader cannot
     * account for.
     *
     * @param string $text
     * @param int $depth
     * @return string
     */
    private static function redactUnstructuredText(string $text, int $depth = 0): string
    {
        $failed = false;
        $result = preg_replace_callback(
            self::keyValuePattern(),
            static function (array $match) use ($depth, &$failed): string {
                $value = $match['value'];
                if ($value === 'true' || $value === 'false' || $value === 'null') {
                    return $match[0];
                }

                $kind = self::sensitiveKind($match['name']);
                $isObject = ($match['obj'] ?? '') !== '' || ($match['arr'] ?? '') !== '';
                if ($kind === self::KEY_PERSONAL || ($kind === self::KEY_CREDENTIAL && !$isObject)) {
                    $quote = ($match['esc'] ?? '') . '"';

                    return $match['key'] . $quote . self::REDACTED . $quote;
                }

                if ($depth >= self::MAX_REDACTION_DEPTH || strlen($value) < 2) {
                    return $match[0];
                }

                // An ordinary key, or a credential holding an object: search inside the value.
                $inner = self::redactUnstructuredText($value, $depth + 1);
                if ($inner === self::REDACTION_FAILED) {
                    $failed = true;
                }

                return $match['key'] . $inner;
            },
            $text
        );

        foreach ([self::SESSION_COOKIE_PATTERN => '$1' . self::REDACTED, self::EMAIL_PATTERN => '$1' . self::REDACTED,
                     self::PHONE_PATTERN => self::REDACTED] as $pattern => $replacement) {
            if ($result === null) {
                break;
            }
            $result = preg_replace($pattern, $replacement, $result);
        }

        return ($result === null || $failed) ? self::REDACTION_FAILED : $result;
    }

    /**
     * The key/value pattern applied to text that is not a JSON document
     *
     * Named groups: "key" is the key and colon, replayed untouched; "esc" the run of
     * backslashes in front of the key's quotes, empty for plain JSON and one or more for JSON
     * embedded in a string; "name" the key itself; "value" the value.
     *
     * An escaped string value ends at the first quote preceded by exactly the key's own run of
     * backslashes. A quote inside it is escaped one level deeper, so its run is longer, and is
     * stepped over whole. Objects and arrays are only taken whole in plain JSON, where the
     * pattern can tell a brace inside a string from a structural one; there it recurses
     * through nested objects and arrays and steps over strings, so "Jane } Shopper" or
     * "1 Main [rear]" does not end the match.
     *
     * @return string
     */
    private static function keyValuePattern(): string
    {
        $plainString = '"(?:[^"\\\\]++|\\\\.)*+"';

        return '/(?<key>(?:(?<esc>\\\\++))?"(?<name>[A-Za-z0-9_\- ]{1,128})(?(esc)\k<esc>)"\s*:\s*)'
            . '(?<value>(?(esc)'
            . '\k<esc>"(?:[^\\\\"]++|\\\\++(?!")|(?!\k<esc>")\\\\++")*+\k<esc>"'
            . '|(?:' . $plainString
            . '|(?<obj>\{(?:[^{}"]++|' . $plainString . '|(?&obj))*+\})'
            . '|(?<arr>\[(?:[^\[\]"]++|' . $plainString . '|(?&arr))*+\])))'
            . '|-?\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?|true|false|null)/';
    }

    /**
     * Check whether an address holds no shopper entered data
     *
     * Typed rather than guarded by instanceof. True here means skip or omit, so a
     * caller that hands over the wrong thing should get a TypeError at its own call
     * site rather than a quiet "empty" that drops billing from the Sezzle payload
     * three layers away. Null stays true: a missing address holds no data.
     *
     * @param Address|null $address
     * @return bool
     */
    public static function isAddressEmpty(?Address $address = null): bool
    {
        if ($address === null) {
            return true;
        }

        foreach (self::ADDRESS_DATA_FIELDS as $field) {
            $value = $address->getData($field);
            if (is_array($value)) {
                $value = implode('', $value);
            }

            if (trim((string)$value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Format to cents
     *
     * @param float $amount
     * @return int
     */
    public static function formatToCents($amount = 0.00)
    {
        $negative = false;
        $str = self::formatMoney($amount);
        if (strcmp($str[0], '-') === 0) {
            // treat it like a positive. then prepend a '-' to the return value.
            $str = substr($str, 1);
            $negative = true;
        }

        $parts = explode('.', $str, 2);
        if (($parts === false) || empty($parts)) {
            return 0;
        }

        if ((strcmp($parts[0], '0') === 0) && (strcmp($parts[1], '00') === 0)) {
            return 0;
        }

        $retVal = '';
        if ($negative) {
            $retVal .= '-';
        }
        $retVal .= ltrim($parts[0] . substr($parts[1], 0, 2), '0');
        return intval($retVal);
    }

    /**
     * Format money
     *
     * @param float $amount
     * @return string
     */
    protected static function formatMoney($amount)
    {
        return sprintf(self::MONEY_FORMAT, $amount);
    }
}
