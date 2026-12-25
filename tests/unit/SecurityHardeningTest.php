<?php

use App\Libraries\FileSecurityService;
use CodeIgniter\Test\CIUnitTestCase;

final class SecurityHardeningTest extends CIUnitTestCase
{
    private string $tempDir;
    private ?string $originalKey = null;

    protected function setUp(): void
    {
        parent::setUp();
        helper('sanitize');
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gso_sec_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);

        $val = getenv('encryption.key');
        $this->originalKey = $val === false ? null : $val;
        putenv('encryption.key=test-encryption-key-32-bytes-minimum-1234');
        $_ENV['encryption.key'] = 'test-encryption-key-32-bytes-minimum-1234';
    }

    protected function tearDown(): void
    {
        if ($this->originalKey === null) {
            putenv('encryption.key');
            unset($_ENV['encryption.key']);
        } else {
            putenv('encryption.key=' . $this->originalKey);
            $_ENV['encryption.key'] = $this->originalKey;
        }

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function testFileSecurityServiceRejectsMissingEncryptionKey(): void
    {
        putenv('encryption.key');
        unset($_ENV['encryption.key'], $_SERVER['encryption.key']);

        $this->expectException(\RuntimeException::class);
        new FileSecurityService();
    }

    public function testFileSecurityServiceRejectsSpoofedHtmlAsPng(): void
    {
        $fakePng = $this->tempDir . DIRECTORY_SEPARATOR . 'evil.png';
        file_put_contents($fakePng, '<html><body><script>alert(1)</script></body></html>');

        $svc    = new FileSecurityService();
        $result = $svc->inspectFile($fakePng, 'evil.png', 'image/png');

        $this->assertFalse($result['safe']);
    }

    public function testFileSecurityServiceRejectsSpoofedPlainTextAsPng(): void
    {
        $fakePng = $this->tempDir . DIRECTORY_SEPARATOR . 'text.png';
        file_put_contents($fakePng, 'just plain text, not a real png image');

        $svc = new FileSecurityService();
        if (!function_exists('finfo_open') && !function_exists('mime_content_type')) {
            $result = $svc->inspectFile($fakePng, 'text.png', 'image/png');
            $this->assertFalse($result['safe']);
            return;
        }

        $result = $svc->inspectFile($fakePng, 'text.png', 'image/png');
        $this->assertFalse($result['safe']);
    }

    public function testFileSecurityServiceRejectsMalformedHexIvOnDecrypt(): void
    {
        $encFile = $this->tempDir . DIRECTORY_SEPARATOR . 'data.enc';
        file_put_contents($encFile, 'ciphertext');

        $svc = new FileSecurityService();
        $this->assertNull($svc->decryptFile($encFile, 'not-hex!', 'bad-tag!'));
    }

    public function testFileSecurityServiceEncryptDecryptSelfContainedRoundTrip(): void
    {
        $src = $this->tempDir . DIRECTORY_SEPARATOR . 'plain.txt';
        $dst = $this->tempDir . DIRECTORY_SEPARATOR . 'plain.enc';
        file_put_contents($src, 'GSO confidential test payload');

        $svc = new FileSecurityService();
        $svc->encryptSelfContained($src, $dst);

        $this->assertNotSame('GSO confidential test payload', file_get_contents($dst));
        $this->assertSame('GSO confidential test payload', $svc->decryptSelfContained($dst));
    }

    public function testStrongPasswordPolicy(): void
    {
        $this->assertNotNull(validate_strong_password('short1A'));
        $this->assertNotNull(validate_strong_password('alllowercase1'));
        $this->assertNotNull(validate_strong_password('ALLUPPERCASE1'));
        $this->assertNotNull(validate_strong_password('NoDigitsHere'));
        $this->assertNull(validate_strong_password('ValidPass123'));
    }
}
