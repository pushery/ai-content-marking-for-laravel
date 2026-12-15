<?php

declare(strict_types=1);

namespace Pushery\AiContentMarking\Mail;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;

/**
 * Signs the marking of a mail with a DKIM signature of its own, on the raw text of the mail.
 *
 * A provider that signs every mail on its way out chooses which fields its signature lists, and
 * Amazon SES lists standard fields only: its signatures leave `Digital-Source-Type` out, and no
 * setting adds it. This signature lists the marking and the fields that bind it to the mail, so a
 * receiver who verifies it knows the marking arrived as it was written.
 *
 * The signature uses `rsa-sha256` and the `relaxed/relaxed` canonicalization of RFC 6376. It lists
 * the marking once more than the mail carries it, so a marking added later breaks the signature.
 * It also lists each of `From`, `Reply-To`, `To`, `Cc`, `Subject`, `MIME-Version` and
 * `Content-Type` the mail carries. `Message-ID`, `Date`, `Return-Path` and `Bounces-To` stay out,
 * since a sender may set or change them on the way out. The body is signed whole.
 *
 * The signature field is written in front of the header section, in the line ending the mail uses,
 * and the mail itself is left as it is. A sender that signs the mail again adds its own signature
 * beside this one.
 */
final readonly class MailMarkingSigner
{
    /** The fields signed beside the marking where the mail carries them, in the order they are listed. */
    public const array BINDING_FIELDS = ['From', 'Reply-To', 'To', 'Cc', 'Subject', 'MIME-Version', 'Content-Type'];

    /** The fewest bits an RSA key of a DKIM signature has, as RFC 8301 requires of a verifier. */
    public const int MINIMUM_KEY_BITS = 1024;

    /** A domain or a selector: labels of letters, digits and inner hyphens, joined by dots. */
    private const string DNS_NAME = '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\z/';

    /** The length of each line the value of `b=` is folded into. */
    private const int SIGNATURE_LINE_LENGTH = 72;

    private OpenSSLAsymmetricKey $key;

    /**
     * @param  string  $privateKey  the RSA private key in PEM form
     * @param  string  $domain  the signing domain, `d=`, whose DNS publishes the public key
     * @param  string  $selector  the selector, `s=`: the public key stands at `<selector>._domainkey.<domain>`
     * @param  string|null  $passphrase  the passphrase of an encrypted private key
     *
     * @throws RuntimeException when the openssl extension of PHP is missing
     * @throws InvalidArgumentException when the domain or the selector is no DNS name, or the key is no RSA private key of at least 1024 bits
     */
    public function __construct(
        #[SensitiveParameter] string $privateKey,
        public string $domain,
        public string $selector,
        #[SensitiveParameter] ?string $passphrase = null,
    ) {
        foreach (['domain' => $domain, 'selector' => $selector] as $name => $value) {
            if (strlen($value) > 253 || preg_match(self::DNS_NAME, $value) !== 1) {
                throw new InvalidArgumentException("The {$name} of a DKIM signature is a DNS name, and \"{$value}\" is none.");
            }
        }

        $key = extension_loaded('openssl') ? openssl_pkey_get_private($privateKey, $passphrase ?? '') : throw new RuntimeException('Signing a mail needs the openssl extension of PHP.');
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $type = is_array($details) ? ($details['type'] ?? null) : null;
        $bits = is_array($details) ? ($details['bits'] ?? null) : null;

        if ($key === false || $type !== OPENSSL_KEYTYPE_RSA || ! is_int($bits)) {
            throw new InvalidArgumentException('The key of a DKIM signature is an RSA private key in PEM form.');
        }

        if ($bits < self::MINIMUM_KEY_BITS) {
            throw new InvalidArgumentException('The key of a DKIM signature has at least '.self::MINIMUM_KEY_BITS." bits, and this one has {$bits}.");
        }

        $this->key = $key;
    }

    /**
     * The mail with a DKIM signature over its marking in front of its header section.
     *
     * @param  string  $message  the raw mail, its header section and its body, as RFC 5322 describes it
     *
     * @throws InvalidArgumentException when the mail carries no marking or no `From` field
     * @throws RuntimeException when openssl cannot sign
     */
    public function sign(string $message): string
    {
        $eol = str_contains($message, "\r\n") ? "\r\n" : "\n";
        [$header, $body] = $this->split($message);
        $fields = $this->fields($header);
        $names = $this->signedNames($fields);

        // Each fold is a line ending and one space: a single space reads the same in every relaxed
        // canonicalization, where a single tab is read as a space by one verifier and kept by another.
        $field = 'DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed; d='.$this->domain.'; s='.$this->selector.';'
            .$eol.' h='.implode(':', $names).';'
            .$eol.' bh='.base64_encode(hash('sha256', $this->canonicalBody($body), true)).';'
            .$eol.' b=';

        // The signature covers each listed field as the receiver selects it, and then its own field
        // with an empty b=, without a line ending after it.
        $data = $this->canonicalFields($fields, $names).$this->canonicalField($field);
        $signature = openssl_sign($data, $raw, $this->key, OPENSSL_ALGO_SHA256) && is_string($raw) ? $raw : throw new RuntimeException('openssl could not sign the mail.');

        return $field.implode($eol.' ', str_split(base64_encode($signature), self::SIGNATURE_LINE_LENGTH)).$eol.$message;
    }

    /**
     * The header section and the body of a mail. The header section ends at the first empty line,
     * and a mail without one is all header section.
     *
     * @return array{string, string}
     */
    private function split(string $message): array
    {
        if (preg_match('/\r?\n\r?\n/', $message, $end, PREG_OFFSET_CAPTURE) !== 1) {
            return [$message, ''];
        }

        return [substr($message, 0, $end[0][1]), substr($message, $end[0][1] + strlen($end[0][0]))];
    }

    /**
     * The fields of a header section in their order, each as its lowercase name and its text as
     * written, folded lines and all.
     *
     * @return list<array{string, string}>
     */
    private function fields(string $header): array
    {
        $fields = [];
        $current = null;

        foreach (preg_split('/\r?\n/', $header) ?: [] as $line) {
            // A line that starts with a space or a tab goes on with the field above it.
            if ($current !== null && preg_match('/^[ \t]/', $line) === 1) {
                $current[1] .= "\r\n".$line;

                continue;
            }

            if ($current !== null) {
                $fields[] = $current;
            }

            $current = preg_match('/^([\x21-\x39\x3B-\x7E]+)[ \t]*:/', $line, $name) === 1 ? [strtolower($name[1]), $line] : null;
        }

        if ($current !== null) {
            $fields[] = $current;
        }

        return $fields;
    }

    /**
     * The names the signature lists: the marking once more than the mail carries it, then each
     * binding field as often as the mail carries it.
     *
     * @param  list<array{string, string}>  $fields
     * @return list<string>
     *
     * @throws InvalidArgumentException when the mail carries no marking or no `From` field
     */
    private function signedNames(array $fields): array
    {
        $counts = array_count_values(array_column($fields, 0));
        $markings = $counts[strtolower(MailMarking::HEADER)] ?? 0;

        if ($markings === 0) {
            throw new InvalidArgumentException('The mail carries no '.MailMarking::HEADER.' field, so there is no marking to sign.');
        }

        if (! isset($counts['from'])) {
            throw new InvalidArgumentException('The mail carries no From field, which a DKIM signature lists in every case.');
        }

        $names = array_fill(0, $markings + 1, MailMarking::HEADER);

        foreach (self::BINDING_FIELDS as $name) {
            array_push($names, ...array_fill(0, $counts[strtolower($name)] ?? 0, $name));
        }

        return $names;
    }

    /**
     * The listed fields in their relaxed form, each selected as a receiver selects it: the last
     * instance not yet taken. A name listed more often than the mail carries it adds nothing.
     *
     * @param  list<array{string, string}>  $fields
     * @param  list<string>  $names
     */
    private function canonicalFields(array $fields, array $names): string
    {
        $taken = [];
        $canonical = '';

        foreach ($names as $name) {
            for ($index = count($fields) - 1; $index >= 0; $index--) {
                if ($fields[$index][0] === strtolower($name) && ! isset($taken[$index])) {
                    $taken[$index] = true;
                    $canonical .= $this->canonicalField($fields[$index][1])."\r\n";

                    break;
                }
            }
        }

        return $canonical;
    }

    /**
     * A field in the relaxed form of RFC 6376: the name in lowercase, the folding taken out, each
     * run of spaces and tabs one space, and none around the colon or at the end.
     */
    private function canonicalField(string $field): string
    {
        $colon = (int) strpos($field, ':');
        $value = (string) preg_replace(['/\r?\n(?=[ \t])/', '/[ \t]+/'], ['', ' '], substr($field, $colon + 1));

        return strtolower(rtrim(substr($field, 0, $colon), " \t")).':'.trim($value, ' ');
    }

    /**
     * A body in the relaxed form of RFC 6376: each run of spaces and tabs one space, none at the end
     * of a line, no empty line at the end, and a line ending after the last line; an empty body
     * stays empty.
     */
    private function canonicalBody(string $body): string
    {
        $lines = array_map(
            static fn (string $line): string => rtrim((string) preg_replace('/[ \t]+/', ' ', $line), ' '),
            preg_split('/\r?\n/', $body) ?: [],
        );

        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines === [] ? '' : implode("\r\n", $lines)."\r\n";
    }
}
