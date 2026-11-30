<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\UploadValidator;
use RuntimeException;
use Tests\TestCase;

final class UploadValidatorTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    public function tearDown(): void
    {
        foreach ($this->temp as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
    }

    /** Builds a $_FILES-style entry around a temp file with the given content. */
    private function upload(string $name, string $content, int $error = UPLOAD_ERR_OK): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, $content);
        $this->temp[] = $tmp;
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => $error, 'size' => strlen($content)];
    }

    private function png(): string
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        return (string) ob_get_clean();
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    public function testRealImageAndPdfAreAccepted(): void
    {
        $v = UploadValidator::profile('document');
        $this->assertSame(null, $v->validate($this->upload('receipt.png', $this->png())));
        $this->assertSame(null, $v->validate($this->upload('Resibo Nov.PDF', $this->pdf())));
    }

    public function testPhpDisguisedAsImageIsRefused(): void
    {
        $v = UploadValidator::profile('document');
        $this->assertContains('does not match', (string) $v->validate($this->upload('photo.png', '<?php system($_GET["c"]); ?>')));
        $this->assertContains('not allowed', (string) $v->validate($this->upload('invoice.php.png', $this->png())));
        $this->assertContains('not allowed', (string) $v->validate($this->upload('shell.phtml', 'x')));
        $this->assertContains('not allowed', (string) $v->validate($this->upload('logo.svg', '<svg onload="alert(1)"/>')));
        $this->assertContains('not allowed', (string) $v->validate($this->upload('.htaccess', 'SetHandler php')));
    }

    public function testImageWithAppendedCodeIsRefused(): void
    {
        $v = UploadValidator::profile('document');
        $polyglot = $this->png() . '<?php echo 1; ?>';
        // PNG header passes MIME sniffing; the embedded code is caught near the start only if present there,
        // so build the classic polyglot with code inside the first 4 KB.
        $this->assertContains('contains code', (string) $v->validate($this->upload('pic.png', $polyglot)));
    }

    public function testWrongTypeSizeAndUploadErrors(): void
    {
        $v = UploadValidator::profile('document');
        $this->assertContains('Allowed file types', (string) $v->validate($this->upload('notes.docx', 'PK')));
        $this->assertContains('no extension', (string) $v->validate($this->upload('receipt', $this->png())));
        $this->assertContains('too large', (string) $v->validate($this->upload('big.pdf', '%PDF-1.4' . str_repeat('0', 5 * 1024 * 1024 + 1))));
        $this->assertContains('empty', (string) $v->validate($this->upload('empty.pdf', '')));
        $this->assertContains('larger than the server allows', (string) $v->validate($this->upload('x.pdf', '', UPLOAD_ERR_INI_SIZE)));
        $this->assertSame('No file was uploaded.', $v->validate(null));
    }

    public function testStoreUsesRandomNameOutsidePublic(): void
    {
        $file = $this->upload('../../public/evil.png', $this->png());
        $stored = UploadValidator::profile('document')->store($file, 'phase3-test');
        $abs = storage_path('private_uploads/' . $stored['path']);
        $this->temp[] = $abs;
        $this->assertTrue(is_file($abs));
        $this->assertTrue((bool) preg_match('#^phase3-test/\d{4}/\d{2}/[0-9a-f]{32}\.png$#', $stored['path']), $stored['path']);
        $this->assertSame('evil.png', $stored['original_name']);
        $this->assertSame('image/png', $stored['mime']);
        $this->assertFalse(str_contains(realpath($abs), DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR));
        $this->assertThrows(RuntimeException::class, fn () => UploadValidator::profile('document')->store($this->upload('a.png', $this->png()), '../public'));
    }
}
