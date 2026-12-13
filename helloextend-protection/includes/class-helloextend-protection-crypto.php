<?php

/**
 * Encryption at rest for the Extend API client secrets and cached access tokens.
 *
 * Values are sealed with libsodium's secretbox (XSalsa20-Poly1305) using a key
 * derived from the Extend Store ID of the environment they belong to. The Store
 * ID lives in the same database and is public on the storefront, so this is
 * obfuscation, not protection against someone who can read the database: it
 * keeps the secrets from being readable at a glance in dumps, backups, logs and
 * admin tools. It was chosen over the WordPress salts so that salt rotation never
 * breaks the plugin's API access.
 *
 * Stored format: "hx1:" . base64(nonce . ciphertext). Values without the prefix
 * are legacy plaintext and are returned unchanged by decrypt(), so reads keep
 * working until the upgrade migration has encrypted them.
 *
 * @since      1.3.3
 * @package    HelloExtend_Protection
 * @author     Extend, Inc.
 * @subpackage HelloExtend_Protection/includes
 * @link       https://extend.com
 */

// Prevent direct access to the file
if (! defined('ABSPATH') ) {
    exit;
}

/**
 * Encrypts and decrypts stored credentials with a Store ID derived key.
 *
 * @since 1.3.3
 */
class HelloExtend_Protection_Crypto
{
    const PREFIX  = 'hx1:';
    const CONTEXT = 'helloextend-credentials-v1';

    /**
     * Whether libsodium (native or WordPress' bundled sodium_compat) is available.
     *
     * @return bool
     */
    public static function is_available()
    {
        return function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open');
    }

    /**
     * Whether a stored value is in the encrypted format.
     *
     * @param  mixed $value Stored value.
     *
     * @return bool
     */
    public static function is_encrypted($value)
    {
        return is_string($value) && strpos($value, self::PREFIX) === 0;
    }

    /**
     * Encrypt a value with a key derived from the given Store ID.
     *
     * Already-encrypted and empty values are returned unchanged, so it is safe to
     * call twice (WordPress runs a settings sanitize callback twice on first save).
     * If libsodium is unavailable the value is returned as plaintext.
     *
     * @param  string $plaintext Value to encrypt.
     * @param  string $store_id  Extend Store ID of the value's environment.
     *
     * @return string
     */
    public static function encrypt($plaintext, $store_id)
    {
        $plaintext = (string) $plaintext;
        if ($plaintext === '' || self::is_encrypted($plaintext)
            || ! self::is_available()
        ) {
            return $plaintext;
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box   = sodium_crypto_secretbox($plaintext, $nonce, self::key($store_id));

        return self::PREFIX . base64_encode($nonce . $box);
    }

    /**
     * Decrypt a stored value with a key derived from the given Store ID.
     *
     * @param  string $stored   Stored value (encrypted or legacy plaintext).
     * @param  string $store_id Extend Store ID of the value's environment.
     *
     * @return string|false The plaintext, or false if it cannot be decrypted
     *                      (wrong Store ID, tampered value, or no libsodium).
     */
    public static function decrypt($stored, $store_id)
    {
        $stored = (string) $stored;
        if (! self::is_encrypted($stored)) {
            return $stored;
        }
        if (! self::is_available()) {
            return false;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return false;
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box   = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($box, $nonce, self::key($store_id));

        return $plain === false ? false : $plain;
    }

    /**
     * Derive the 32-byte secretbox key from a Store ID.
     *
     * @param  string $store_id Extend Store ID.
     *
     * @return string
     */
    private static function key($store_id)
    {
        return hash_hmac('sha256', trim((string) $store_id), self::CONTEXT, true);
    }
}
