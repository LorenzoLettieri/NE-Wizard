<?php

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\BillingException;
use App\Services\Billing\InvoiceFileExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Support\FatturaPaXml;
use ZipArchive;

class InvoiceFileExtractorTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    /** @return array{path: string, name: string} */
    private function upload(string $name, string $content): array
    {
        $path = $this->files[] = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($path, $content);

        return ['path' => $path, 'name' => $name];
    }

    private function zip(array $entries): string
    {
        $path = $this->files[] = (string) tempnam(sys_get_temp_dir(), 'test');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return (string) file_get_contents($path);
    }

    private function signed(): string
    {
        return (string) file_get_contents(__DIR__.'/../../../Fixtures/fatturapa/firmata.xml.p7m');
    }

    public function test_opens_nested_zip_and_ignores_other_files(): void
    {
        $xml = FatturaPaXml::issued();
        $result = (new InvoiceFileExtractor)->extract([$this->upload('anno.zip', $this->zip([
            'IT123_00001.xml' => $xml,
            'IT123_00001_metaDato.xml' => '<FileMetadati/>',
            'IT123_00001_MT_001.xml' => '<FileMetadati/>',
            'leggimi.pdf' => '%PDF-1.4',
            'interno.zip' => $this->zip(['IT123_00002.xml' => $xml]),
        ]))]);

        $this->assertSame(['anno.zip / IT123_00001.xml', 'anno.zip / interno.zip / IT123_00002.xml'], array_column($result['documents'], 'name'));
        $this->assertSame([], $result['problems']);
        $this->assertSame(1, $result['ignored']);
    }

    public function test_third_level_of_zip_is_refused(): void
    {
        $deep = $this->zip(['c.zip' => $this->zip(['b.zip' => $this->zip(['a.xml' => FatturaPaXml::issued()])])]);
        $result = (new InvoiceFileExtractor)->extract([$this->upload('d.zip', $deep)]);

        $this->assertSame([], $result['documents']);
        $this->assertCount(1, $result['problems']);
    }

    public function test_opens_signed_files_binary_and_base64(): void
    {
        $base64 = chunk_split(base64_encode($this->signed()));
        $result = (new InvoiceFileExtractor)->extract([
            $this->upload('a.xml.p7m', $this->signed()),
            $this->upload('b.xml.p7m', $base64),
            $this->upload('c.xml.p7m', "-----BEGIN PKCS7-----\n{$base64}-----END PKCS7-----\n"),
        ]);

        $this->assertSame([], $result['problems']);
        $this->assertCount(3, $result['documents']);

        foreach ($result['documents'] as $document) {
            $this->assertStringContainsString('<Numero>77/A</Numero>', $document['xml']);
        }
    }

    public function test_broken_signature_is_reported(): void
    {
        $result = (new InvoiceFileExtractor)->extract([
            $this->upload('a.xml.p7m', substr($this->signed(), 0, 300)),
            $this->upload('b.xml.p7m', 'testo qualunque'),
        ]);

        $this->assertCount(2, $result['problems']);
    }

    public function test_limits_count_the_extracted_bytes(): void
    {
        // 2 MB di spazi diventano pochi KB nell'archivio
        $bomb = $this->upload('bomba.zip', $this->zip(['a.xml' => '<a>'.str_repeat(' ', 2 * 1024 * 1024).'</a>']));

        $this->assertCount(1, (new InvoiceFileExtractor(maxFileBytes: 1024 * 1024))->extract([$bomb])['problems']);

        $this->expectException(BillingException::class);
        (new InvoiceFileExtractor(maxTotalBytes: 1024 * 1024))->extract([$bomb]);
    }

    public function test_limits_the_number_of_files(): void
    {
        $this->expectException(BillingException::class);
        (new InvoiceFileExtractor(maxFiles: 1))->extract([$this->upload('a.zip', $this->zip(['a.xml' => '<a/>', 'b.xml' => '<b/>']))]);
    }
}
