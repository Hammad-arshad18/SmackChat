<?php

namespace App\Support;

use RuntimeException;

/**
 * How a stored file is encrypted. What is in a bucket, or on this server's disk, is only readable
 * with a key that is never kept beside it.
 *
 * The name of an encrypted file says so, and which key it has: `{uuid}.enc{kid}{token}.{ext}`.
 *   kid    8 hex, which of this server's keys it was made with (`smackchat.files.key`, else APP_KEY)
 *   token  32 hex, random. The file's own key is HKDF-SHA256(server key, salt = token, info = "file").
 * A copy made inside a bucket keeps that part of the name, and so its key. A name without it is a
 * file from before, which is stored as it is.
 *
 * The file itself (version 1), which `resources/js/lib/sealed.js` reads and writes too:
 *   header  16 bytes: 89 "SMKF" 0D 0A 01 (the last is the version), 7 random bytes, 00
 *   chunks  the file in pieces of 65536 bytes, each AES-256-GCM: ciphertext, then the 16-byte tag.
 *           nonce = the 7 random bytes, the number of the chunk (4 bytes, big-endian, from 0),
 *           then 01 for the last chunk and 00 for the others. AAD = the header.
 * An empty file is one last chunk of nothing. The mark on the last chunk is what shows a file
 * that was cut short. Change both sides or neither, and raise the version instead of changing 01.
 */
final class FileCipher
{
    public const HEADER = 16;

    public const CHUNK = 65536;

    public const TAG = 16;

    /** What an encrypted file is stored as, whatever it is. */
    public const STORED_AS = 'application/octet-stream';

    private const MAGIC = "\x89SMKF\r\n\x01";

    private const NAME = '/\.enc([0-9a-f]{8})([0-9a-f]{32})\.[A-Za-z0-9]+$/';

    /** The same in SQL, for rows whose file is not encrypted yet: `where path not like`. */
    public const NAME_LIKE = '%.enc________________________________________.%';

    /** Whether new files are encrypted. Reading one that is works either way. */
    public static function on(): bool
    {
        return (bool) config('smackchat.files.encrypt') && self::roots() !== [];
    }

    /** The part of a new file's name that says it is encrypted, and with what. */
    public static function newSeal(): string
    {
        $root = self::roots()[0] ?? throw new RuntimeException('This server has no key to encrypt files with.');

        return 'enc'.self::id($root).bin2hex(random_bytes(16));
    }

    /** That part of a name, or null for a file that is stored as it is. */
    public static function sealOf(string $path): ?string
    {
        return preg_match(self::NAME, $path, $found) ? 'enc'.$found[1].$found[2] : null;
    }

    /** The key of the file with this name: 32 bytes, or null for one that is stored as it is. */
    public static function keyFor(string $path): ?string
    {
        if (! preg_match(self::NAME, $path, $found)) {
            return null;
        }

        foreach (self::roots() as $root) {
            if (self::id($root) === $found[1]) {
                return hash_hkdf('sha256', $root, 32, 'file', hex2bin($found[2]));
            }
        }

        // Said plainly: with another APP_KEY and none of the former ones, these files cannot be opened.
        throw new RuntimeException('The key this file was encrypted with is not known to this server any more.');
    }

    /** How large the file is once it is opened. */
    public static function plainSize(int $stored): int
    {
        $body = $stored - self::HEADER;
        $full = intdiv(max(0, $body), self::CHUNK + self::TAG);
        $rest = $body - $full * (self::CHUNK + self::TAG);

        if ($body < self::TAG || ($rest > 0 && $rest < self::TAG)) {
            throw new DamagedFile('That is not an encrypted file.');
        }

        return $full * self::CHUNK + max(0, $rest - self::TAG);
    }

    public static function storedSize(int $plain): int
    {
        return self::HEADER + $plain + max(1, (int) ceil($plain / self::CHUNK)) * self::TAG;
    }

    /**
     * Encrypts everything that is left of `$from` into `$to`.
     *
     * @param  resource  $from
     * @param  resource  $to
     * @param  string|null  $prefix  the 7 random bytes, given only by a test
     * @return int how many bytes were read
     */
    public static function encrypt($from, $to, string $key, ?string $prefix = null): int
    {
        $header = self::MAGIC.($prefix ?? random_bytes(7))."\0";
        self::put($to, $header);
        $read = 0;
        $chunk = self::take($from, self::CHUNK);

        for ($number = 0; ; $number++) {
            $next = $chunk === '' ? '' : self::take($from, self::CHUNK);
            $sealed = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, self::nonce($header, $number, $next === ''), $tag, $header, self::TAG);

            if ($sealed === false) {
                throw new RuntimeException('The file could not be encrypted.');
            }

            self::put($to, $sealed.$tag);
            $read += strlen($chunk);

            if ($next === '') {
                return $read;
            }

            $chunk = $next;
        }
    }

    /**
     * Opens an encrypted file, a piece at a time. Each piece is checked before it is passed on, and
     * a file that was changed or cut short ends with an exception, not with its last piece.
     *
     * @param  resource  $from
     * @param  callable(string): mixed  $each  false stops: no more is wanted
     */
    public static function decrypt($from, string $key, callable $each): void
    {
        $header = self::take($from, self::HEADER);

        if (strlen($header) !== self::HEADER || ! str_starts_with($header, self::MAGIC)) {
            throw new DamagedFile('That is not an encrypted file.');
        }

        $chunk = self::take($from, self::CHUNK + self::TAG);

        for ($number = 0; ; $number++) {
            $next = strlen($chunk) === self::CHUNK + self::TAG ? self::take($from, self::CHUNK + self::TAG) : '';
            $plain = strlen($chunk) < self::TAG ? false : openssl_decrypt(
                substr($chunk, 0, -self::TAG), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                self::nonce($header, $number, $next === ''), substr($chunk, -self::TAG), $header,
            );

            if ($plain === false) {
                throw new DamagedFile('The encrypted file is damaged.');
            }

            if ($each($plain) === false || $next === '') {
                return;
            }

            $chunk = $next;
        }
    }

    /** A small file as a whole. */
    public static function seal(string $contents, string $key): string
    {
        [$from, $to] = [self::memory($contents), self::memory()];

        try {
            self::encrypt($from, $to, $key);
            rewind($to);

            return (string) stream_get_contents($to);
        } finally {
            fclose($from);
            fclose($to);
        }
    }

    /**
     * The opened file, or its first `$most` bytes.
     *
     * @param  resource  $from
     */
    public static function open($from, string $key, ?int $most = null): string
    {
        $plain = '';
        self::decrypt($from, $key, function (string $piece) use (&$plain, $most) {
            $plain .= $piece;

            return $most === null || strlen($plain) < $most;
        });

        return $most === null ? $plain : substr($plain, 0, $most);
    }

    /**
     * This server's keys, the one in use first. Each is drawn from a secret of the server, so that
     * the secret itself is never used on a file.
     *
     * @return list<string>
     */
    private static function roots(): array
    {
        $secrets = [
            config('smackchat.files.key'),
            ...(array) config('smackchat.files.previous_keys'),
            config('app.key'),
            ...(array) config('app.previous_keys'),
        ];

        return array_values(array_unique(array_map(
            fn (string $secret) => hash_hkdf('sha256', self::bytes($secret), 32, 'smackchat files v1'),
            array_filter($secrets, fn ($secret) => is_string($secret) && $secret !== ''),
        )));
    }

    private static function bytes(string $secret): string
    {
        return str_starts_with($secret, 'base64:') ? (string) base64_decode(substr($secret, 7)) : $secret;
    }

    /** Says which key it is without saying anything of the key. */
    private static function id(string $root): string
    {
        return substr(hash('sha256', 'smackchat files key id'.$root), 0, 8);
    }

    private static function nonce(string $header, int $number, bool $last): string
    {
        return substr($header, 8, 7).pack('N', $number).($last ? "\x01" : "\x00");
    }

    /**
     * Exactly this many bytes, or what is left: one read of a file that comes over the network gives fewer.
     *
     * @param  resource  $from
     */
    private static function take($from, int $bytes): string
    {
        $taken = '';

        while (strlen($taken) < $bytes && ! feof($from)) {
            $piece = fread($from, $bytes - strlen($taken));

            if ($piece === false) {
                throw new RuntimeException('The file could not be read.');
            }

            $taken .= $piece;
        }

        return $taken;
    }

    /** @param  resource  $to */
    private static function put($to, string $bytes): void
    {
        if (fwrite($to, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The file could not be written.');
        }
    }

    /** @return resource */
    private static function memory(string $contents = '')
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
