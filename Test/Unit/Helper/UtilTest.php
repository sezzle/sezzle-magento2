<?php

namespace Sezzle\Sezzlepay\Test\Unit\Helper;

use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sezzle\Sezzlepay\Helper\Util;
use stdClass;
use TypeError;

/**
 * @covers \Sezzle\Sezzlepay\Helper\Util
 */
class UtilTest extends TestCase
{
    /**
     * Callers reach for this before they know whether an address exists at all, and
     * an address that is not there holds no shopper data.
     */
    public function testNullIsEmpty(): void
    {
        $this->assertTrue(Util::isAddressEmpty(null));
    }

    public function testNoArgumentIsEmpty(): void
    {
        $this->assertTrue(Util::isAddressEmpty());
    }

    /**
     * True means skip or omit, so the wrong type has to be loud. Answering "empty"
     * would drop billing_address from the Sezzle payload and re-point the identity
     * fields at shipping, far from whoever passed the wrong thing.
     */
    public function testUnrelatedObjectIsRejected(): void
    {
        $this->expectException(TypeError::class);

        Util::isAddressEmpty(new stdClass());
    }

    public function testStringIsRejected(): void
    {
        $this->expectException(TypeError::class);

        Util::isAddressEmpty('123 Main St');
    }

    public function testUntouchedAddressIsEmpty(): void
    {
        $this->assertTrue(Util::isAddressEmpty($this->buildAddress([])));
    }

    /**
     * Magento pre-selects the store default country on every address form, so a
     * country is not evidence the shopper typed anything.
     */
    public function testCountryAloneIsEmpty(): void
    {
        $this->assertTrue(Util::isAddressEmpty($this->buildAddress(['country_id' => 'US'])));
    }

    public function testBlankStreetLinesAreEmpty(): void
    {
        $this->assertTrue(Util::isAddressEmpty($this->buildAddress(['street' => ['', '']])));
    }

    public function testWhitespaceIsEmpty(): void
    {
        $address = $this->buildAddress(['firstname' => '   ', 'city' => "\t"]);

        $this->assertTrue(Util::isAddressEmpty($address));
    }

    public function testEmptyStringsAreEmpty(): void
    {
        $address = $this->buildAddress(['firstname' => '', 'postcode' => '']);

        $this->assertTrue(Util::isAddressEmpty($address));
    }

    public function testASingleFieldIsEnoughToCount(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['firstname' => 'Jane'])));
    }

    /**
     * Street arrives as an array, so it is joined before being judged.
     */
    public function testStreetLineCounts(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['street' => ['123 Main St']])));
    }

    public function testLaterStreetLineCounts(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['street' => ['', 'Apt 4']])));
    }

    /**
     * A numeric field is still shopper data once cast to string.
     */
    public function testRegionIdCounts(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['region_id' => 33])));
    }

    public function testCompanyCounts(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['company' => 'Sezzle'])));
    }

    public function testVatIdCounts(): void
    {
        $this->assertFalse(Util::isAddressEmpty($this->buildAddress(['vat_id' => 'GB123'])));
    }

    /**
     * The ignored country must not mask a field that does count.
     */
    public function testCountryAlongsideRealDataCounts(): void
    {
        $address = $this->buildAddress(['country_id' => 'US', 'city' => 'Minneapolis']);

        $this->assertFalse(Util::isAddressEmpty($address));
    }

    /**
     * The exact payload AuthenticationService::getToken() hands the logger. Both the
     * merchant's private key and the bearer token minted from it used to be written to
     * var/log/sezzlepay.log in cleartext, which merchants email to support.
     */
    public function testAuthenticationPayloadHidesTheCredentialsButKeepsTheContext(): void
    {
        $redacted = Util::redactSensitive([
            'log_origin' => 'getToken',
            'request' => [
                'uri' => 'https://gateway.sezzle.com/v2/authentication',
                'body' => [
                    'public_key' => 'test-public-key',
                    'private_key' => 'test-private-key',
                    'cancel_url' => '/cancel'
                ]
            ],
            'response' => ['body' => ['token' => 'eyJhbGciOi.SECRET', 'merchant_uuid' => 'mu-123']]
        ]);

        $this->assertSame(Util::REDACTED, $redacted['request']['body']['private_key']);
        $this->assertSame(Util::REDACTED, $redacted['response']['body']['token']);

        // Everything support actually reads a log for has to survive redaction.
        $this->assertSame('getToken', $redacted['log_origin']);
        $this->assertSame('https://gateway.sezzle.com/v2/authentication', $redacted['request']['uri']);
        $this->assertSame('mu-123', $redacted['response']['body']['merchant_uuid']);
    }

    /**
     * The public key is already handed to the browser by the checkout config provider,
     * so it is not a secret - and it is what tells support which merchant account a log
     * line came from.
     */
    public function testPublicKeyIsNotRedacted(): void
    {
        $redacted = Util::redactSensitive(['public_key' => 'test-public-key']);

        $this->assertSame('test-public-key', $redacted['public_key']);
    }

    public function testMatchingIgnoresCaseAndReachesNestedValues(): void
    {
        $redacted = Util::redactSensitive(['Token' => 'x', 'a' => ['PRIVATE_KEY' => 'y', 'keep' => 'z']]);

        $this->assertSame(Util::REDACTED, $redacted['Token']);
        $this->assertSame(Util::REDACTED, $redacted['a']['PRIVATE_KEY']);
        $this->assertSame('z', $redacted['a']['keep']);
    }

    public function testNonStringValuesArePreserved(): void
    {
        $redacted = Util::redactSensitive(['amount' => 1234, 'ok' => true, 'missing' => null]);

        $this->assertSame(1234, $redacted['amount']);
        $this->assertTrue($redacted['ok']);
        $this->assertNull($redacted['missing']);
    }

    /**
     * Gateway\Http\Client logs the response body exactly as curl returned it, so the
     * credential arrives as raw JSON inside a string value rather than as an array key.
     */
    public function testCredentialsInsideASerializedStringAreRedacted(): void
    {
        $redacted = Util::redactSensitive([
            'response' => ['body' => '{"order":{"uuid":"abc"},"token":"eyJ0eXAi.RAW"}']
        ]);

        $this->assertStringNotContainsString('eyJ0eXAi.RAW', $redacted['response']['body']);
        $this->assertStringContainsString('"uuid":"abc"', $redacted['response']['body']);
    }

    /**
     * A value holding an escaped quote must not end the match early and leave the
     * remainder of the secret in the log.
     */
    public function testEscapedQuotesInsideASecretDoNotTruncateTheMatch(): void
    {
        $redacted = Util::redactSensitiveText('{"access_token":"a\\"bSECRET","keep":"yes"}');

        $this->assertStringNotContainsString('SECRET', $redacted);
        $this->assertStringContainsString('"keep":"yes"', $redacted);
    }

    /**
     * The sink cannot rely on call sites spelling a credential field the way this list does,
     * which was the whole reason for redacting here rather than at each call site.
     */
    #[DataProvider('credentialKeySpellingProvider')]
    public function testCredentialKeyVariantsAreRedacted(string $key): void
    {
        $redacted = Util::redactSensitive([$key => 'LEAK']);
        $this->assertSame(Util::REDACTED, $redacted[$key], $key . ' was left readable');

        $asText = Util::redactSensitiveText('{"' . $key . '":"LEAK"}');
        $this->assertStringNotContainsString('LEAK', $asText, $key . ' was left readable in raw JSON');
    }

    /**
     * @return array<string, string[]>
     */
    public static function credentialKeySpellingProvider(): array
    {
        return [
            'snake case' => ['private_key'],
            'camel case' => ['privateKey'],
            'prefixed' => ['sezzle_private_key'],
            'prefixed token' => ['merchant_token'],
            'header style' => ['X-Api-Key'],
            'upper case' => ['PASSWORD']
        ];
    }

    /**
     * Over-redaction is the safe direction, but not at the cost of the diagnostics support
     * reads. A key that merely contains a sensitive word is not itself a credential.
     */
    public function testKeysThatOnlyContainASensitiveWordStayReadable(): void
    {
        $redacted = Util::redactSensitive([
            'sezzle_tokenize_status' => 'complete',
            'public_key' => 'pk_visible',
            'publicKey' => 'pk_visible_too'
        ]);

        $this->assertSame('complete', $redacted['sezzle_tokenize_status']);
        $this->assertSame('pk_visible', $redacted['public_key']);
        $this->assertSame('pk_visible_too', $redacted['publicKey']);
    }

    /**
     * A number is still a credential. Key matching covers this in an array payload, but a body
     * logged as raw JSON only has the text matcher to rely on. A null or boolean carries
     * nothing, and is kept so the reader can tell "not set" from "removed".
     */
    public function testNonStringCredentialValuesInRawJsonAreRedacted(): void
    {
        $redacted = Util::redactSensitiveText('{"token":1234567,"secret":null,"amount":99}');

        $this->assertStringNotContainsString('1234567', $redacted);
        $this->assertStringContainsString('"secret":null', $redacted);
        // An ordinary numeric field is untouched.
        $this->assertStringContainsString('"amount":99', $redacted);
    }

    /**
     * Gateway\Http\Client logs curl's response body verbatim, so a body that itself contains a
     * JSON document arrives with its inner quotes escaped. The key is then \"token\" rather
     * than "token", which a pattern expecting a bare quote walks straight past.
     */
    public function testCredentialsInsideEscapedEmbeddedJsonAreRedacted(): void
    {
        $redacted = Util::redactSensitiveText(
            '{"uri":"/v2/authentication","body":"{\"token\":\"LEAKED\",\"public_key\":\"pk_ok\"}"}'
        );

        $this->assertStringNotContainsString('LEAKED', $redacted);
        // The document stays parseable and the identifying fields stay readable.
        $this->assertStringContainsString('pk_ok', $redacted);
        $this->assertStringContainsString('"uri":"/v2/authentication"', $redacted);
        $this->assertIsArray(json_decode($redacted, true));
    }

    /**
     * preg_replace_callback() returns null past pcre.backtrack_limit, which a large response
     * body can reach. Dropping the line is the safe direction, but a bare empty string leaves
     * a support engineer unable to tell a blank line from a lost one.
     */
    public function testAFailedRedactionSaysSoRatherThanWritingAnEmptyLine(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            // Not a JSON document on its own, so it takes the pattern path rather than json_decode.
            $result = Util::redactSensitiveText('response: {"token":"' . str_repeat('a', 5000) . '"}');
        } finally {
            ini_set('pcre.backtrack_limit', (string)$limit);
        }

        $this->assertSame(Util::REDACTION_FAILED, $result);
        $this->assertNotSame('', $result);
    }

    /**
     * Logging runs on the order-failure path ahead of the authorization release, so it
     * must not exhaust the stack whatever it is handed.
     */
    public function testDeeplyNestedPayloadIsCappedWithoutLeaking(): void
    {
        $payload = 'leaf';
        for ($i = 0; $i < 25; $i++) {
            $payload = ['private_key' => 'LEAK', 'next' => $payload];
        }

        $encoded = json_encode(Util::redactSensitive($payload));

        $this->assertStringNotContainsString('LEAK', $encoded);
    }

    /**
     * The customer block CustomerRequestBuilder puts on every session request. Name, contact
     * details, date of birth and both addresses all used to reach var/log/sezzlepay.log, and
     * from there the merchant-logs upload.
     */
    public function testSessionCustomerBlockHidesShopperPii(): void
    {
        $address = [
            'name' => 'Jane Shopper',
            'street' => '123 Main St',
            'street2' => 'Apt 4',
            'city' => 'Minneapolis',
            'state' => 'MN',
            'postal_code' => '55401',
            'country_code' => 'US',
            'phone' => '6125550100'
        ];
        $redacted = Util::redactSensitive([
            'log_origin' => 'placeRequest',
            'request' => ['body' => ['customer' => [
                'tokenize' => true,
                'email' => 'jane@example.com',
                'first_name' => 'Jane',
                'last_name' => 'Shopper',
                'phone' => '6125550100',
                'dob' => '1990-01-31',
                'shipping_address' => $address,
                'billing_address' => $address
            ]]]
        ]);

        $customer = $redacted['request']['body']['customer'];
        foreach (['email', 'first_name', 'last_name', 'phone', 'dob', 'shipping_address', 'billing_address'] as $key) {
            $this->assertSame(Util::REDACTED, $customer[$key], $key . ' was left readable');
        }
        $this->assertTrue($customer['tokenize']);

        $encoded = json_encode($redacted);
        foreach (['Jane', 'Shopper', 'jane@example.com', '6125550100', '1990-01-31', 'Main St', '55401'] as $pii) {
            $this->assertStringNotContainsString($pii, $encoded);
        }
    }

    /**
     * Gateway\Http\Client logs response bodies as the raw string curl returned, so a customer
     * or order read only has the text matcher between it and the log.
     */
    public function testShopperPiiInARawResponseBodyIsRedacted(): void
    {
        $body = '{"uuid":"order-123","customer":{"email":"jane@example.com","first_name":"Jane",'
            . '"last_name":"Shopper","phone":"6125550100","dob":"1990-01-31",'
            . '"billing_address":{"name":"Jane Shopper","street":"123 Main St","postal_code":"55401"}},'
            . '"items":[{"name":"Blue Shirt","sku":"SKU-1","quantity":1}],"authorization":null}';

        $redacted = Util::redactSensitiveText($body);

        foreach (['Jane', 'jane@example.com', '6125550100', '1990-01-31', 'Main St', '55401'] as $pii) {
            $this->assertStringNotContainsString($pii, $redacted);
        }
        // Order and item details are what support reads the log for.
        $this->assertStringContainsString('"uuid":"order-123"', $redacted);
        $this->assertStringContainsString('"name":"Blue Shirt"', $redacted);
        $this->assertIsArray(json_decode($redacted, true));
    }

    public function testShopperPiiInsideEscapedEmbeddedJsonIsRedacted(): void
    {
        $redacted = Util::redactSensitiveText(
            '{"body":"{\\"email\\":\\"jane@example.com\\",\\"shipping_address\\":{\\"city\\":\\"Minneapolis\\"},'
            . '\\"order_uuid\\":\\"ou-1\\"}"}'
        );

        $this->assertStringNotContainsString('jane@example.com', $redacted);
        $this->assertStringNotContainsString('Minneapolis', $redacted);
        $this->assertStringContainsString('ou-1', $redacted);
        $decoded = json_decode($redacted, true);
        $this->assertIsArray($decoded);
        $this->assertIsArray(json_decode($decoded['body'], true));
    }

    /**
     * Magento stores street lines as an array, which the text matcher has to take whole.
     */
    public function testStreetLinesArrayIsRedactedInRawJson(): void
    {
        $redacted = Util::redactSensitiveText('{"street":["123 Main St","Apt 4"],"quote_id":"42"}');

        $this->assertStringNotContainsString('Main St', $redacted);
        $this->assertStringContainsString('"quote_id":"42"', $redacted);
    }

    /**
     * Exception messages arrive as plain strings, and Magento's validation messages quote the
     * address they rejected.
     */
    public function testEmailInFreeTextIsRedacted(): void
    {
        $redacted = Util::redactSensitiveText('"jane.o+test@mail.example.co.uk" is not a valid email address.');

        $this->assertStringNotContainsString('jane.o+test@mail.example.co.uk', $redacted);
        $this->assertStringContainsString('is not a valid email address', $redacted);
    }

    #[DataProvider('piiKeySpellingProvider')]
    public function testPiiKeyVariantsAreRedacted(string $key): void
    {
        $redacted = Util::redactSensitive([$key => 'LEAK']);
        $this->assertSame(Util::REDACTED, $redacted[$key], $key . ' was left readable');

        $asText = Util::redactSensitiveText('{"' . $key . '":"LEAK"}');
        $this->assertStringNotContainsString('LEAK', $asText, $key . ' was left readable in raw JSON');
    }

    /**
     * @return array<string, string[]>
     */
    public static function piiKeySpellingProvider(): array
    {
        return [
            'customer email' => ['customer_email'],
            'camel case first name' => ['firstName'],
            'magento last name' => ['lastname'],
            'phone number' => ['phone_number'],
            'magento telephone' => ['telephone'],
            'date of birth' => ['date_of_birth'],
            'dob upper case' => ['DOB'],
            'postcode' => ['postcode'],
            'zip code' => ['zipCode'],
            'second street line' => ['street2'],
            'ip address' => ['remote_ip_address'],
            'session id' => ['session_id'],
            'magento session id' => ['SESSID_session_id']
        ];
    }

    /**
     * The identifiers that let support find the shopper in the right system are pseudonymous,
     * and losing them would make the log useless for the checkout failures it exists for.
     */
    public function testIdentifiersAndOrderDetailsStayReadable(): void
    {
        $payload = [
            'quote_id' => '42',
            'order_id' => '100000001',
            'order_uuid' => 'ou-1',
            'customer_uuid' => 'cu-1',
            'merchant_uuid' => 'mu-1',
            'reference_id' => '100000001',
            'state' => 'processing',
            'country_code' => 'US',
            'checkout_url' => 'https://checkout.sezzle.com/?id=ou-1',
            'billing_address_required' => true,
            'items' => [['name' => 'Blue Shirt', 'sku' => 'SKU-1']]
        ];

        $this->assertSame($payload, Util::redactSensitive($payload));
    }

    /**
     * Cron\SezzleLog re-redacts the log file line by line before upload, so a line an earlier
     * version wrote in Monolog's line format must come out clean.
     */
    public function testAMonologLineFromAnOlderVersionIsRedacted(): void
    {
        $line = '[2026-11-29T10:00:00.000000+00:00] sezzlepay.INFO: abc123 {"log_origin":"getToken",'
            . '"request":{"body":{"public_key":"pk","private_key":"sk_LEAK"}},'
            . '"response":{"body":{"token":"tok_LEAK","customer":{"dob":"1990-01-31"}}}} [] []';

        $redacted = Util::redactSensitiveText($line);

        $this->assertStringNotContainsString('LEAK', $redacted);
        $this->assertStringNotContainsString('1990-01-31', $redacted);
        $this->assertStringContainsString('"public_key":"pk"', $redacted);
        $this->assertStringEndsWith('[] []', $redacted);
    }

    /**
     * Key splitting runs on every key in every payload. If it went through PCRE, a pattern
     * that gave up would leave no words to match, and the key would be treated as ordinary.
     */
    public function testACrippledPcreDoesNotLetACredentialKeyThrough(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $redacted = Util::redactSensitive(['merchant_token' => 'LEAK', 'customerEmail' => 'LEAK']);
        } finally {
            ini_set('pcre.backtrack_limit', (string)$limit);
        }

        $this->assertSame(Util::REDACTED, $redacted['merchant_token']);
        $this->assertSame(Util::REDACTED, $redacted['customerEmail']);
    }

    /**
     * Before this module hashed it, the raw session ID was the first word of every message,
     * and the upload and the admin download re-read lines written before the upgrade.
     */
    public function testARawSessionIdOnAnOlderLineIsReplacedWithItsReference(): void
    {
        $redacted = Util::redactLogLine(
            '[2026-11-29T10:00:00+00:00] sezzlepay.INFO: 8a7b6c5d4e3f0a1b2c3d4e5f6a {"quote_id":"42"} [] []'
        );

        $this->assertStringNotContainsString('8a7b6c5d4e3f0a1b2c3d4e5f6a', $redacted);
        $this->assertSame(
            '[2026-11-29T10:00:00+00:00] sezzlepay.INFO: '
            . Util::sessionReference('8a7b6c5d4e3f0a1b2c3d4e5f6a') . ' {"quote_id":"42"} [] []',
            $redacted
        );
    }

    #[DataProvider('currentLogLineProvider')]
    public function testALineThisVersionWroteKeepsItsReference(string $line): void
    {
        $this->assertSame($line, Util::redactLogLine($line));
    }

    /**
     * @return array<string, string[]>
     */
    public static function currentLogLineProvider(): array
    {
        return [
            'hashed reference' => ['[2026-11-29T10:00:00+00:00] sezzle.INFO: 0123456789ab {"quote_id":"42"} [] []'],
            'no session' => ['[2026-11-29T10:00:00+00:00] sezzle.INFO: - ****Cron started**** [] []']
        ];
    }

    /**
     * Each 6-hourly upload used to write the whole file back into itself, so a response body
     * can sit three levels of escaping deep.
     */
    public function testPiiEscapedSeveralLevelsDeepIsRedacted(): void
    {
        $q = '\\\\\\"';
        $line = '[2026-11-29T10:00:00+00:00] sezzle.INFO: - {"request":{"body":{"log":"older line '
            . $q . 'dob' . $q . ':' . $q . '1990-01-31' . $q . ',' . $q . 'first_name' . $q . ':' . $q . 'Jane' . $q
            . '"}}} [] []';

        $redacted = Util::redactLogLine($line);

        $this->assertStringNotContainsString('1990-01-31', $redacted);
        $this->assertStringNotContainsString('Jane', $redacted);
    }

    /**
     * A bracket or brace inside a value must not end the match and leave the rest of the
     * value, or the rest of the address, in the log.
     */
    #[DataProvider('bracketInsideAValueProvider')]
    public function testABracketInsideAValueDoesNotEndTheMatch(string $json, array $leaks): void
    {
        foreach ([$json, 'not json: ' . $json] as $text) {
            $redacted = Util::redactSensitiveText($text);
            foreach ($leaks as $leak) {
                $this->assertStringNotContainsString($leak, $redacted, $text);
            }
        }
        $this->assertIsArray(json_decode(Util::redactSensitiveText($json), true));
    }

    /**
     * @return array<string, array>
     */
    public static function bracketInsideAValueProvider(): array
    {
        return [
            'bracket in a street line' => ['{"street":["1 Main [rear]","Apt 4 Jane"]}', ['Main', 'Jane']],
            'closing bracket first' => ['{"street":["Unit 4] 1 Main St","Apt 9"]}', ['Main', 'Apt 9']],
            'brace in an address name' => [
                '{"billing_address":{"name":"Jane } Shopper","company":"Acme","city":"Mpls"}}',
                ['Jane', 'Shopper', 'Acme', 'Mpls']
            ]
        ];
    }

    /**
     * Address name, company and region are only PII inside an address, so the address is
     * dropped whole however deeply it nests.
     */
    public function testAnAddressWithANestedObjectIsDroppedWhole(): void
    {
        $json = '{"billing_address":{"name":"Jane Shopper","company":"Acme","region":{"region_code":"MN"},'
            . '"extension_attributes":{},"city":"Mpls"},"addresses":[{"name":"Jane Shopper","company":"Acme"}]}';

        foreach ([$json, 'not json: ' . $json] as $text) {
            $redacted = Util::redactSensitiveText($text);
            foreach (['Jane', 'Acme', 'MN', 'Mpls'] as $leak) {
                $this->assertStringNotContainsString($leak, $redacted, $text);
            }
        }
    }

    #[DataProvider('freeTextPiiProvider')]
    public function testPiiInFreeTextIsRedacted(string $text, string $leak): void
    {
        $this->assertStringNotContainsString($leak, Util::redactSensitiveText($text));
    }

    /**
     * @return array<string, string[]>
     */
    public static function freeTextPiiProvider(): array
    {
        return [
            'url encoded email' => ['redirect?email=jane%40example.com&x=1', 'jane'],
            'phone with dashes' => ['Customer phone 612-555-0100 rejected', '555-0100'],
            'phone with brackets' => ['call (612) 555-0100', '555-0100'],
            'session cookie' => ['Cookie: PHPSESSID=abc123; other=1', 'abc123'],
            'magento session cookie' => ['Cookie: frontend=abc123', 'abc123'],
            'non-ascii local part' => ['josé@example.com wrote', 'jos']
        ];
    }

    /**
     * Matching on whole words keeps short endings from swallowing ordinary keys, and a flag
     * is kept whatever its key.
     */
    public function testDiagnosticKeysThatEndLikeAPiiWordStayReadable(): void
    {
        $payload = [
            'capacity' => 5,
            'ethnicity' => 'n/a',
            'send_email' => false,
            'is_guest_email' => true,
            'gzip' => true,
            'checkout_session_id' => 'cs-1'
        ];

        $this->assertSame($payload, Util::redactSensitive($payload));
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $this->assertSame($encoded, Util::redactSensitiveText($encoded));
    }

    /**
     * Sezzle's token and authorization objects carry the approval flag and expiry next to the
     * one secret leaf.
     */
    public function testACredentialObjectIsWalkedIntoRatherThanDropped(): void
    {
        $json = '{"token":{"token":"tok_LEAK","expiration":"2026-12-01"},'
            . '"authorization":{"approved":true,"expiration":"2026-12-08"}}';

        foreach ([$json, 'not json: ' . $json] as $text) {
            $redacted = Util::redactSensitiveText($text);
            $this->assertStringNotContainsString('tok_LEAK', $redacted, $text);
            $this->assertStringContainsString('"approved":true', $redacted, $text);
            $this->assertStringContainsString('2026-12-01', $redacted, $text);
        }
    }

    #[DataProvider('moreKeysProvider')]
    public function testMorePiiKeysAreRedacted(string $key): void
    {
        $redacted = Util::redactSensitive([$key => 'LEAK']);
        $this->assertSame(Util::REDACTED, $redacted[$key], $key . ' was left readable');

        foreach (['{"' . $key . '":"LEAK"}', 'not json: {"' . $key . '":"LEAK"}'] as $text) {
            $this->assertStringNotContainsString('LEAK', Util::redactSensitiveText($text), $key);
        }
    }

    /**
     * @return array<string, string[]>
     */
    public static function moreKeysProvider(): array
    {
        return array_combine(
            ['customer_name', 'shipping_name', 'mobile', 'postal', 'line1', 'remote_ip', 'e_mail', 'E-mail',
                'customeremail', 'XApiKey'],
            array_map(
                static fn(string $key): array => [$key],
                ['customer_name', 'shipping_name', 'mobile', 'postal', 'line1', 'remote_ip', 'e_mail', 'E-mail',
                    'customeremail', 'XApiKey']
            )
        );
    }

    /**
     * The email pattern runs on every logged string and every line of the upload, so a long
     * run of local-part characters must not make it scan to the end of the run from every
     * position in it.
     */
    public function testTheEmailPatternStaysLinearOnLongRuns(): void
    {
        $text = str_repeat(str_repeat('a', 22000) . '@', 50);

        $started = microtime(true);
        Util::redactSensitiveText($text);

        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    /**
     * Run on serialized text, the email pattern must not start inside a JSON escape and leave
     * a dangling backslash, which breaks the JSON and leaks the start of the address.
     */
    #[DataProvider('escapedEmailProvider')]
    public function testAnEmailAfterAJsonEscapeKeepsTheEscapeIntact(string $text, string $expected): void
    {
        $this->assertSame($expected, Util::redactSensitiveText($text));
    }

    /**
     * @return array<string, string[]>
     */
    public static function escapedEmailProvider(): array
    {
        return [
            'after a newline escape' => [
                'error: "Bad:\njane@example.com"',
                'error: "Bad:\n' . Util::REDACTED . '"'
            ],
            'unicode escape in the local part' => [
                'error: "josé@example.com"',
                'error: "' . Util::REDACTED . '"'
            ],
            'decoded json' => [
                '{"m":"Bad:\njane@example.com"}',
                '{"m":"Bad:\n' . Util::REDACTED . '"}'
            ]
        ];
    }

    /**
     * @param array $data
     * @return Address|MockObject
     */
    private function buildAddress(array $data)
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->getMock();

        $address->method('getData')->willReturnCallback(
            static function ($field = null) use ($data) {
                return $field === null ? $data : ($data[$field] ?? null);
            }
        );

        return $address;
    }
}
