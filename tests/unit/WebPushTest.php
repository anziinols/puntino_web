<?php

use App\Libraries\WebPush;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Encrypting and signing push messages. No push service is asked: post() is replaced.
 *
 * @internal
 */
final class WebPushTest extends CIUnitTestCase
{
    // The example of RFC 8291, section 5 and appendix A
    private const TEXT        = 'When I grow up, I want to be a watermelon';
    private const OWN_PUBLIC  = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';
    private const OWN_PRIVATE = 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw';
    private const DEVICE      = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
    private const AUTH        = 'BTBZMqHH6r4Tts7J_aSIgg';
    private const SALT        = 'DGv6ra1nlYgDCS1FRnbzlw';
    private const ENCRYPTED   = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';
    private const ENDPOINT    = 'https://fcm.googleapis.com/fcm/send/abc';

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyFile = tempnam(sys_get_temp_dir(), 'push');
        unlink($this->keyFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        parent::tearDown();
    }

    private static function decode(string $text): string
    {
        return base64_decode(strtr($text, '-_', '+/'));
    }

    /** Answers every message with $status and keeps what was sent. */
    private function push(int $status = 201): WebPush
    {
        return new class ($this->keyFile, $status) extends WebPush {
            public array $headers = [];
            public string $body   = '';

            public function __construct(string $path, private int $status)
            {
                parent::__construct($path);
            }

            protected function post(string $url, array $headers, string $body): array
            {
                [$this->headers, $this->body] = [$headers, $body];

                return [$this->status, ''];
            }
        };
    }

    public function testEncryptsAsInTheExampleOfTheStandard(): void
    {
        $der = hex2bin('30770201010420') . self::decode(self::OWN_PRIVATE) . hex2bin('a00a06082a8648ce3d030107a144034200') . self::decode(self::OWN_PUBLIC);
        $own = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . '-----END EC PRIVATE KEY-----');

        $this->assertSame(self::decode(self::ENCRYPTED), WebPush::encrypt(self::TEXT, self::decode(self::DEVICE), self::decode(self::AUTH), self::decode(self::SALT), $own));
    }

    public function testSignsForThePushServiceWithAKeyThatStaysTheSame(): void
    {
        for ($i = 0; $i < 50; $i++) { // the numbers of a signature differ in length now and then
            $push = $this->push();
            $this->assertSame('sent', $push->send(['endpoint' => self::ENDPOINT, 'p256dh' => self::DEVICE, 'auth' => self::AUTH], ['title' => 'x'], 60, 'race-1'));
            $this->assertSame(1, preg_match('/^vapid t=([\w-]+\.([\w-]+))\.([\w-]+), k=([\w-]+)$/', $push->headers['Authorization'], $m));
            $this->assertSame($push->publicKey(), $m[4]);
            $this->assertSame('https://fcm.googleapis.com', json_decode(self::decode($m[2]), true)['aud']);
            $this->assertSame(64, strlen($signature = self::decode($m[3])));

            $number = static fn (string $n) => "\x02" . chr(strlen($n = (ord(($n = ltrim($n, "\0"))[0]) > 127 ? "\0" : '') . $n)) . $n;
            $der    = $number(substr($signature, 0, 32)) . $number(substr($signature, 32));
            $public = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($this->keyFile)))['key'];
            $this->assertSame(1, openssl_verify($m[1], "\x30" . chr(strlen($der)) . $der, $public, OPENSSL_ALGO_SHA256));
        }
    }

    public function testTellsADeviceThatIsGoneFromAFailure(): void
    {
        $device = ['endpoint' => self::ENDPOINT, 'p256dh' => self::DEVICE, 'auth' => self::AUTH];

        $this->assertSame('gone', $this->push(410)->send($device, [], 60, 'x'));
        $this->assertSame('gone', $this->push(404)->send($device, [], 60, 'x'));
        $this->assertSame('failed', $this->push(500)->send($device, [], 60, 'x'));
        $this->assertSame('failed', $this->push()->send(['p256dh' => str_repeat('A', 87)] + $device, [], 60, 'x')); // no point on the curve
    }

    public function testAcceptsOnlyThePushServicesOfBrowsers(): void
    {
        foreach ([self::ENDPOINT, 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-par02p.notify.windows.com/w/?token=x'] as $endpoint) {
            $this->assertTrue(WebPush::isValid($endpoint, self::DEVICE, self::AUTH), $endpoint);
        }
        foreach (['http://fcm.googleapis.com/x', 'https://localhost/x', 'https://evil.com/fcm.googleapis.com/', 'https://evilgoogleapis.com/x', 'https://fcm.googleapis.com.evil.com/x', 'https://fcm.googleapis.com@evil.com/x', ''] as $endpoint) {
            $this->assertFalse(WebPush::isValid($endpoint, self::DEVICE, self::AUTH), $endpoint);
        }
        $this->assertFalse(WebPush::isValid(self::ENDPOINT, 'short', self::AUTH));
        $this->assertFalse(WebPush::isValid(self::ENDPOINT, self::DEVICE, 'short'));
    }
}
