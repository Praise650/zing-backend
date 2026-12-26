<?php

use App\Jobs\GenerateStudySet;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['ai.huggingface.token' => 'test-token']);
    Queue::fake();
});

/** A small real PDF; each string is one page, an empty one has no text. */
function pdfFile(array $pages): UploadedFile
{
    $count = count($pages);
    $kids = implode(' ', array_map(fn ($i) => (4 + $i * 2).' 0 R', array_keys($pages)));
    $objects = [
        1 => '<</Type/Catalog/Pages 2 0 R>>',
        2 => "<</Type/Pages/Kids[{$kids}]/Count {$count}>>",
        3 => '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
    ];

    foreach ($pages as $i => $text) {
        $stream = $text === '' ? '' : "BT /F1 12 Tf 10 100 Td ({$text}) Tj ET";
        $objects[4 + $i * 2] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 600 200]/Resources<</Font<</F1 3 0 R>>>>/Contents '.(5 + $i * 2).' 0 R>>';
        $objects[5 + $i * 2] = '<</Length '.strlen($stream).">>stream\n{$stream}\nendstream";
    }

    $pdf = "%PDF-1.4\n";

    foreach ($objects as $id => $body) {
        $pdf .= "{$id} 0 obj{$body}endobj\n";
    }

    return UploadedFile::fake()->createWithContent('notes.pdf', $pdf."trailer<</Root 1 0 R>>\n%%EOF");
}

function docxFile(string $xml, string $entry = 'word/document.xml'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString($entry, $xml);
    $zip->close();
    $file = UploadedFile::fake()->createWithContent('notes.docx', file_get_contents($path));
    unlink($path);

    return $file;
}

function wordXml(string $body): string
{
    return '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>';
}

function upload(?UploadedFile $file, array $change = [], string $key = 'file-key-0001')
{
    app('auth')->forgetGuards();
    $user = User::first() ?? User::factory()->create();

    return test()->withToken($user->createToken('t')->plainTextToken)->post('/api/v1/generations', [
        'type' => 'pdf',
        'file_name' => 'notes.pdf',
        ...array_filter(['file' => $file]),
        ...$change,
    ], ['Idempotency-Key' => $key, 'Accept' => 'application/json']);
}

function queuedInput(): array
{
    return Generation::sole()->input;
}

it('extracts text from a PDF', function () {
    upload(pdfFile(['Mitochondria make energy for the cell.']))->assertStatus(202);

    expect(queuedInput()['text'])->toBe('Mitochondria make energy for the cell.');
    Queue::assertPushed(GenerateStudySet::class);
});

it('renders a scanned PDF to page images and leaves nothing on disk', function () {
    upload(pdfFile(['', '']))->assertStatus(202);

    $images = queuedInput()['images'];
    expect($images)->toHaveCount(2)
        ->and(getimagesizefromstring(base64_decode($images[0]))['mime'])->toBe('image/jpeg')
        ->and(File::glob(storage_path('framework/cache/pages-*')))->toBe([]);
});

it('extracts text from a DOCX', function () {
    upload(docxFile(wordXml('<w:p><w:r><w:t>Cells</w:t><w:tab/><w:t>divide.</w:t></w:r></w:p><w:p><w:r><w:t>Often.</w:t></w:r></w:p>')))
        ->assertStatus(202);

    expect(queuedInput()['text'])->toBe("Cells\tdivide.\nOften.");
});

it('shrinks a photo and accepts it whatever it claims to be', function () {
    upload(UploadedFile::fake()->image('page.png', 3000, 1500), ['type' => 'scan'])->assertStatus(202);

    $size = getimagesizefromstring(base64_decode(queuedInput()['images'][0]));
    expect([$size[0], $size[1], $size['mime']])->toBe([2000, 1000, 'image/jpeg']);
});

it('sends page images to the model', function () {
    Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"summaryText":"Ok."}']]]])]);

    upload(UploadedFile::fake()->image('page.jpg', 100, 100))->assertStatus(202);
    app()->call([new GenerateStudySet(Generation::sole()->id), 'handle']);

    expect(Generation::sole()->result['summaryText'])->toBe('Ok.');

    Http::assertSent(fn ($request) => str_starts_with(
        $request['messages'][1]['content'][1]['image_url']['url'],
        'data:image/jpeg;base64,',
    ));
});

it('gives a readable error for files it cannot use', function (Closure $file, string $message) {
    config(['ai.files.max_pdf_pages' => 3, 'ai.files.max_scanned_pages' => 1, 'ai.files.max_docx_xml_bytes' => 2000,
        'ai.files.max_image_pixels' => 10_000, 'ai.max_characters' => 40]);

    upload($file())->assertStatus(422)->assertJsonPath('errors.file.0', $message);

    $this->assertDatabaseCount('generations', 0);
    Queue::assertNothingPushed();
})->with([
    'wrong type' => [fn () => UploadedFile::fake()->createWithContent('a.pdf', 'just text'), 'Please upload a PDF, DOCX, JPEG or PNG file.'],
    'other zip' => [fn () => docxFile('x', 'other.txt'), 'Please upload a PDF, DOCX, JPEG or PNG file.'],
    'old or locked Office file' => [fn () => UploadedFile::fake()->createWithContent('a.docx', "\xD0\xCF\x11\xE0rest"), 'Password-protected and old .doc files are not supported.'],
    'damaged PDF' => [fn () => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 nonsense'), 'We could not read this file. It may be damaged.'],
    'too many pages' => [fn () => pdfFile(['a', 'b', 'c', 'd']), 'This PDF has too many pages. The limit is 3.'],
    'too many scanned pages' => [fn () => pdfFile(['', '']), 'Scanned documents can be up to 1 pages.'],
    'too much text' => [fn () => pdfFile([str_repeat('a', 41)]), 'This material is too long. The limit is 40 characters.'],
    'empty document' => [fn () => docxFile(wordXml('<w:p/>')), 'We could not find any text in this document.'],
    'broken XML' => [fn () => docxFile('<w:document'), 'We could not read this file. It may be damaged.'],
    'entity attack' => [fn () => docxFile('<!DOCTYPE x [<!ENTITY a "aaaa">]><x>&a;</x>'), 'We could not read this file. It may be damaged.'],
    'zip bomb' => [fn () => docxFile(wordXml(str_repeat('<w:p/>', 1000))), 'This document is too large to process.'],
    'huge image' => [fn () => UploadedFile::fake()->image('a.jpg', 200, 200), 'This image is too large. Please use a smaller photo.'],
]);

it('says when a PDF is password-protected', function () {
    Process::fake(['*' => Process::result(errorOutput: 'Command Line Error: Incorrect password', exitCode: 1)]);

    upload(pdfFile(['x']))->assertStatus(422)
        ->assertJsonPath('message', 'This PDF is password-protected. Remove the password and try again.');
});

it('rejects an oversized file', function () {
    upload(UploadedFile::fake()->create('a.pdf', 20 * 1024 + 1))->assertStatus(422)
        ->assertJsonPath('message', 'This file is too large. The limit is 20 MB.');
});

it('takes either text or a file, not both', function () {
    upload(null)->assertStatus(422)->assertJsonValidationErrorFor('text');
    upload(pdfFile(['x']), ['text' => 'also'])->assertStatus(422)->assertJsonValidationErrorFor('text');
});

it('does not read a repeated upload twice', function () {
    $first = upload(pdfFile(['Mitochondria make energy for the cell.']))->json('data.id');

    Process::fake();
    upload(pdfFile(['Mitochondria make energy for the cell.']))->assertStatus(202)->assertJsonPath('data.id', $first);
    upload(pdfFile(['Another document entirely, not the same.']))->assertStatus(409);
    Process::assertNothingRan();
});

it('turns a sideways camera photo upright', function () {
    // Left half black, tagged "rotate 90 degrees clockwise to view" (EXIF 6).
    $image = imagecreatetruecolor(200, 100);
    imagefill($image, 0, 0, 0xFFFFFF);
    imagefilledrectangle($image, 0, 0, 99, 99, 0);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();
    $exif = "Exif\0\0MM\0*".pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, 6, 0, 0);
    $jpeg = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

    upload(UploadedFile::fake()->createWithContent('photo.jpg', $jpeg), ['type' => 'scan'])->assertStatus(202);

    $result = imagecreatefromstring(base64_decode(queuedInput()['images'][0]));
    $isDark = fn (int $x, int $y) => (imagecolorat($result, $x, $y) & 0xFF) < 128;

    // The black half ends up on top, and the metadata is gone.
    expect([imagesx($result), imagesy($result)])->toBe([100, 200])
        ->and($isDark(50, 40))->toBeTrue()
        ->and($isDark(50, 160))->toBeFalse()
        ->and(base64_decode(queuedInput()['images'][0]))->not->toContain('Exif');
});
