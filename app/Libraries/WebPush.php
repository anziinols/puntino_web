<?php

namespace App\Libraries;

use OpenSSLAsymmetricKey;
use RuntimeException;
use Throwable;

/**
 * Sends a message to a browser through its maker's push service (Google, Mozilla, Apple, Microsoft), which wakes the phone
 * or computer even when the app is closed. Written out here instead of a package, because the Updates page pulls the code
 * from Git and does not run Composer.
 *
 * Messages are encrypted for the device (RFC 8291, aes128gcm) and signed with the server's own key pair (VAPID, RFC 8292).
 * That pair is made on first use and kept in writable/credentials/push-key.pem. Without that file every device has to be
 * subscribed again; the Tickets page does so by itself when it is next opened there.
 */
class WebPush
{
    /** Push services a message may go to: the address comes from the browser, so nothing else is accepted. */
    private const SERVICES = '#^https://([a-z0-9-]+\.)*(googleapis\.com|google\.com|push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com)/#i';

    /** Seconds to wait for a push service. */
    private const TIMEOUT = 5;

    /** Start of a P-256 public key in DER; the 65 bytes of the point follow. */
    private const POINT_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private string $path;

    public function __construct(?string $path = null)
    {
        helper('secure_file');
        $this->path = $path ?? WRITEPATH . 'credentials' . DIRECTORY_SEPARATOR . 'push-key.pem';
    }

    /** The server's public key as browsers want it when they subscribe (base64url). */
    public function publicKey(): string
    {
        return self::base64url(self::point($this->key()));
    }

    /** Is this what a browser gives when it subscribes? */
    public static function isValid(string $endpoint, string $p256dh, string $auth): bool
    {
        $point = self::decode($p256dh);

        return strlen($endpoint) <= 2000 && preg_match(self::SERVICES, $endpoint) === 1
            && strlen($point) === 65 && $point[0] === "\x04" && strlen(self::decode($auth)) === 16;
    }

    /**
     * @param array{endpoint: string, p256dh: string, auth: string} $device
     * @param array                                                 $message given as JSON to the "push" event of public/sw.js
     * @param int                                                   $ttl     seconds the push service keeps it for a device that is off
     * @param string                                                $topic   a waiting message with the same topic is replaced
     *
     * @return string sent, gone (the device no longer wants messages: forget it) or failed
     */
    public function send(array $device, array $message, int $ttl, string $topic): string
    {
        try {
            $response = $this->post($device['endpoint'], [
                'Authorization'    => $this->authorization($device['endpoint']),
                'Content-Type'     => 'application/octet-stream',
                'Content-Encoding' => 'aes128gcm',
                'TTL'              => (string) max(0, $ttl),
                'Urgency'          => 'high', // otherwise a sleeping phone gets it when it next wakes
                'Topic'            => substr(hash('sha256', $topic), 0, 32),
            ], self::encrypt(json_encode($message, JSON_THROW_ON_ERROR), self::decode($device['p256dh']), self::decode($device['auth'])));
        } catch (Throwable $e) {
            log_message('error', 'Push: not sent: {msg}', ['msg' => $e->getMessage()]);

            return 'failed';
        }

        [$status, $body] = $response;
        if ($status >= 200 && $status < 300) {
            return 'sent';
        }
        if ($status === 404 || $status === 410) {
            return 'gone';
        }
        log_message('error', 'Push: {host} answered {status}: {body}', ['host' => parse_url($device['endpoint'], PHP_URL_HOST), 'status' => $status, 'body' => mb_substr($body, 0, 300)]);

        return 'failed';
    }

    /**
     * One encrypted record, as RFC 8291 lays it out. $salt and $own are only given by the test, to repeat the RFC's example.
     *
     * @param string $point the device's public key (65 bytes)
     * @param string $auth  the device's secret (16 bytes)
     */
    public static function encrypt(string $text, string $point, string $auth, ?string $salt = null, ?OpenSSLAsymmetricKey $own = null): string
    {
        $own  ??= self::newKey(); // a new key pair for every message
        $salt ??= random_bytes(16);
        $pem    = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::POINT_PREFIX) . $point), 64, "\n") . '-----END PUBLIC KEY-----';
        $device = openssl_pkey_get_public($pem);
        $shared = $device === false ? false : openssl_pkey_derive($device, $own);
        if ($shared === false) {
            throw new RuntimeException('The key of the device is not usable.');
        }

        $mine  = self::point($own);
        $key   = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $point . $mine, $auth);
        $cek   = hash_hkdf('sha256', $key, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $key, 12, "Content-Encoding: nonce\0", $salt);
        $body  = openssl_encrypt($text . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt . pack('N', 4096) . chr(strlen($mine)) . $mine . $body . $tag;
    }

    /** @return array{0: int, 1: string} status and body */
    protected function post(string $url, array $headers, string $body): array
    {
        $response = single_service('curlrequest')->post($url, [
            'headers' => $headers, 'body' => $body, 'timeout' => self::TIMEOUT, 'connect_timeout' => self::TIMEOUT, 'http_errors' => false, 'allow_redirects' => false,
        ]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /** Proves to the push service that the message comes from the server the device subscribed to. */
    private function authorization(string $endpoint): string
    {
        $url    = parse_url($endpoint);
        $claims = [
            'aud' => $url['scheme'] . '://' . $url['host'],
            'exp' => time() + 12 * HOUR,
            'sub' => preg_replace('#^http://#', 'https://', config('App')->baseURL), // who sends: it must be https
        ];
        $token = self::base64url('{"typ":"JWT","alg":"ES256"}') . '.' . self::base64url(json_encode($claims, JSON_UNESCAPED_SLASHES));
        if (! openssl_sign($token, $der, $this->key(), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The message could not be signed.');
        }

        return 'vapid t=' . $token . '.' . self::base64url(self::rawSignature($der)) . ', k=' . $this->publicKey();
    }

    /** OpenSSL gives the two numbers of a signature in DER; a token wants them as 32 bytes each. */
    private static function rawSignature(string $der): string
    {
        $r = substr($der, 4, ord($der[3]));
        $s = substr($der, 6 + strlen($r));

        return implode('', array_map(static fn ($n) => str_pad(ltrim($n, "\0"), 32, "\0", STR_PAD_LEFT), [$r, $s]));
    }

    /** The server's key pair, made on first use. */
    private function key(): OpenSSLAsymmetricKey
    {
        if (! is_file($this->path)) {
            if (! openssl_pkey_export(self::newKey(), $pem, null, self::keyOptions())) {
                throw new RuntimeException('The push key could not be created.');
            }
            secure_write($this->path, $pem);
        }

        return openssl_pkey_get_private((string) file_get_contents($this->path))
            ?: throw new RuntimeException('The push key in writable/credentials is not readable.');
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(self::keyOptions()) ?: throw new RuntimeException('OpenSSL could not create a key: ' . openssl_error_string());
    }

    private static function keyOptions(): array
    {
        return [
            'config'           => APPPATH . 'Config/openssl.cnf',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
            'private_key_bits' => 2048, // not used for this kind of key, but PHP refuses to go on without it
        ];
    }

    /** The 65 bytes of a key pair's public key. */
    private static function point(OpenSSLAsymmetricKey $key): string
    {
        return substr(base64_decode(preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key'])), -65);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }
}
