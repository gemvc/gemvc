<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use Gemvc\Http\Auth\Hs256TokenVerifier;
use Gemvc\Http\Auth\Rs256TokenVerifier;
use Gemvc\Http\Auth\TokenVerifierFactory;
use Gemvc\Http\Auth\TokenVerifierInterface;
use Gemvc\Http\JWTToken;
use Gemvc\Http\Request;
use PHPUnit\Framework\TestCase;

final class TokenVerifierTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    private string $privateKeyPem = '';
    private string $publicKeyPem = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = $_ENV;
        TokenVerifierFactory::setDefault(null);

        $_ENV['TOKEN_SECRET'] = 'test-hs256-secret-key-at-least-32-chars!!';
        $_ENV['TOKEN_ISSUER'] = 'gemvc-test';
        unset($_ENV['TOKEN_VERIFY_ALG'], $_ENV['TOKEN_PRIVATE_KEY'], $_ENV['TOKEN_PRIVATE_KEY_PATH'], $_ENV['TOKEN_PUBLIC_KEY'], $_ENV['TOKEN_PUBLIC_KEY_PATH'], $_ENV['TOKEN_AUDIENCE']);

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($key);
        $exported = openssl_pkey_export($key, $privPem);
        $this->assertTrue($exported);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $this->assertIsString($details['key'] ?? null);

        $this->privateKeyPem = (string) $privPem;
        $this->publicKeyPem = $details['key'];
    }

    protected function tearDown(): void
    {
        TokenVerifierFactory::setDefault(null);
        $_ENV = $this->savedEnv;
        parent::tearDown();
    }

    public function testHs256DefaultVerifiesHs256AndRejectsRs256(): void
    {
        $_ENV['TOKEN_PRIVATE_KEY'] = $this->privateKeyPem;

        $hsMint = new JWTToken();
        $hsMint->role = 'admin';
        $hsJwt = $hsMint->createAccessToken(42);

        $rsMint = new JWTToken();
        $rsMint->role = 'admin';
        $rsJwt = $rsMint->createAsymmetricAccessToken(42);

        $verifier = new JWTToken();
        $result = $verifier->verify($hsJwt);
        $this->assertInstanceOf(JWTToken::class, $result);
        $this->assertSame(42, $result->user_id);
        $this->assertSame('admin', $result->role);

        // Algorithm confusion prevention: HS256 verifier must reject RS256 token
        $rsAttempt = new JWTToken();
        $this->assertFalse($rsAttempt->verify($rsJwt));
    }

    public function testRs256EnvVerifiesRs256AndRejectsHs256(): void
    {
        $_ENV['TOKEN_PRIVATE_KEY'] = $this->privateKeyPem;
        $_ENV['TOKEN_PUBLIC_KEY'] = $this->publicKeyPem;
        $_ENV['TOKEN_VERIFY_ALG'] = 'RS256';

        $rsMint = new JWTToken();
        $rsMint->role = 'editor';
        $rsJwt = $rsMint->createAsymmetricAccessToken(99);

        $hsMint = new JWTToken();
        $hsJwt = $hsMint->createAccessToken(99);

        // End-to-end via Request::auth()
        $request = new Request();
        $request->authorizationHeader = 'Bearer ' . $rsJwt;
        $this->assertTrue($request->auth(['editor']));
        $this->assertSame(99, $request->userId());

        // RS256 mode must reject HS256 token (no fallback)
        $badRequest = new Request();
        $badRequest->authorizationHeader = 'Bearer ' . $hsJwt;
        $this->assertFalse($badRequest->auth());
        $this->assertSame(403, $badRequest->returnResponse()->response_code);
    }

    public function testRs256SupportsPublicKeyPath(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gemvc_pub_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, $this->publicKeyPem);

        try {
            $_ENV['TOKEN_PRIVATE_KEY'] = $this->privateKeyPem;
            $_ENV['TOKEN_PUBLIC_KEY_PATH'] = $tmp;
            $_ENV['TOKEN_VERIFY_ALG'] = 'RS256';

            $mint = new JWTToken();
            $jwt = $mint->createAsymmetricAccessToken(7);

            $verified = (new JWTToken())->verify($jwt);
            $this->assertInstanceOf(JWTToken::class, $verified);
            $this->assertSame(7, $verified->user_id);
        } finally {
            @unlink($tmp);
        }
    }

    public function testUnsupportedVerifyAlgFailsClosed(): void
    {
        $_ENV['TOKEN_VERIFY_ALG'] = 'NONE';
        $this->expectException(\RuntimeException::class);
        TokenVerifierFactory::resolve();
    }

    public function testCustomTokenVerifierCanBePluggedIntoFactory(): void
    {
        $custom = new class implements TokenVerifierInterface {
            public function decode(string $rawToken): \stdClass
            {
                return (object) [
                    'user_id' => 777,
                    'role' => 'service',
                    'iss' => 'gemvc-test',
                    'exp' => time() + 300,
                    'type' => 'access',
                ];
            }
        };

        TokenVerifierFactory::setDefault($custom);

        $request = new Request();
        $request->authorizationHeader = 'Bearer custom.opaque.token';
        $this->assertTrue($request->auth(['service']));
        $this->assertSame(777, $request->userId());
        $this->assertInstanceOf(Hs256TokenVerifier::class, new Hs256TokenVerifier('secret'));
        $this->assertInstanceOf(Rs256TokenVerifier::class, new Rs256TokenVerifier($this->publicKeyPem));
    }

    public function testHs256AccessTokenWithAudienceVerifies(): void
    {
        $_ENV['TOKEN_AUDIENCE'] = 'customer-api';
        $mint = new JWTToken();
        $jwt = $mint->createAccessToken(42);
        $verified = (new JWTToken())->verify($jwt);
        $this->assertInstanceOf(JWTToken::class, $verified);
        $this->assertSame('customer-api', $verified->aud);
    }

    public function testRs256AccessTokenWithAudienceVerifies(): void
    {
        $_ENV['TOKEN_PRIVATE_KEY'] = $this->privateKeyPem;
        $_ENV['TOKEN_PUBLIC_KEY'] = $this->publicKeyPem;
        $_ENV['TOKEN_VERIFY_ALG'] = 'RS256';
        $_ENV['TOKEN_AUDIENCE'] = 'customer-api';

        $jwt = (new JWTToken())->createAsymmetricAccessToken(11);
        $verified = (new JWTToken())->verify($jwt);
        $this->assertInstanceOf(JWTToken::class, $verified);
        $this->assertSame(11, $verified->user_id);
        $this->assertSame('customer-api', $verified->aud);
    }
}
