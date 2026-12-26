<?php

namespace App\Services\Generation;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Turns an upload into what the model can read: text, or page images. The type
 * comes from the file's content; its name and declared type are not trusted.
 */
class DocumentReader
{
    private const UNREADABLE = 'We could not read this file. It may be damaged.';

    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array{text: string}|array{images: list<string>} Images are base64 JPEG
     *
     * @throws ValidationException with a message safe to show the user
     */
    public function read(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $head = (string) file_get_contents($path, length: 8);

        return match (true) {
            str_starts_with($head, '%PDF-') => $this->pdf($path),
            str_starts_with($head, "PK\x03\x04") => $this->docx($path),
            str_starts_with($head, "\xFF\xD8\xFF"),
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => ['images' => [$this->image($path)]],
            // Encrypted Office files and old .doc files share this container.
            str_starts_with($head, "\xD0\xCF\x11\xE0") => $this->fail('Password-protected and old .doc files are not supported.'),
            default => $this->fail('Please upload a PDF, DOCX, JPEG or PNG file.'),
        };
    }

    private function pdf(string $path): array
    {
        preg_match('/^Pages:\s+(\d+)/m', $this->run(['pdfinfo', $path]), $match);
        $pages = (int) ($match[1] ?? 0);

        if ($pages < 1) {
            $this->fail(self::UNREADABLE);
        }

        if ($pages > config('ai.files.max_pdf_pages')) {
            $this->fail('This PDF has too many pages. The limit is '.config('ai.files.max_pdf_pages').'.');
        }

        $text = $this->run(['pdftotext', '-enc', 'UTF-8', $path, '-']);

        // Almost no text per page means the pages are pictures of text.
        if (mb_strlen((string) preg_replace('/\s+/u', '', mb_scrub($text))) >= 20 * $pages) {
            return $this->text($text);
        }

        if ($pages > config('ai.files.max_scanned_pages')) {
            $this->fail('Scanned documents can be up to '.config('ai.files.max_scanned_pages').' pages.');
        }

        return ['images' => $this->render($path)];
    }

    /** @return list<string> */
    private function render(string $path): array
    {
        $directory = storage_path('framework/cache/pages-'.Str::uuid());
        File::makeDirectory($directory, 0700);

        try {
            // -scale-to bounds memory however large the page claims to be.
            $this->run(['pdftoppm', '-jpeg', '-scale-to', (string) config('ai.files.image_edge'), $path, "{$directory}/page"]);

            $images = collect(File::files($directory))
                ->map(fn ($page) => $page->getPathname())
                ->sort()
                ->map(fn (string $page) => base64_encode(File::get($page)))
                ->values()->all();
        } finally {
            File::deleteDirectory($directory);
        }

        return $images ?: $this->fail(self::UNREADABLE);
    }

    private function run(array $command): string
    {
        $result = Process::timeout(30)->run($command);

        if ($result->successful()) {
            return $result->output();
        }

        if ($result->exitCode() === 127) {
            throw new RuntimeException("{$command[0]} is not installed");
        }

        $this->fail(str_contains($result->errorOutput(), 'Incorrect password')
            ? 'This PDF is password-protected. Remove the password and try again.'
            : self::UNREADABLE);
    }

    private function docx(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->fail(self::UNREADABLE);
        }

        $limit = config('ai.files.max_docx_xml_bytes');
        $stream = $zip->getStream('word/document.xml');

        if ($stream === false) {
            $this->fail('Please upload a PDF, DOCX, JPEG or PNG file.');
        }

        // Read at most the limit: the size a zip declares can be a lie.
        $xml = stream_get_contents($stream, $limit + 1);
        fclose($stream);
        $zip->close();

        if (strlen((string) $xml) > $limit) {
            $this->fail('This document is too large to process.');
        }

        // Word never writes a DTD; entity tricks need one.
        if ($xml === false || $xml === '' || stripos($xml, '<!DOCTYPE') !== false) {
            $this->fail(self::UNREADABLE);
        }

        return $this->text($this->wordText($xml));
    }

    private function wordText(string $xml): string
    {
        $previous = libxml_use_internal_errors(true);
        $reader = XMLReader::XML($xml, flags: LIBXML_NONET);
        $text = '';

        while ($reader->read()) {
            if ($reader->namespaceURI !== self::WORD) {
                continue;
            }

            if ($reader->nodeType === XMLReader::ELEMENT) {
                $text .= match ($reader->localName) {
                    't' => $reader->readString(),
                    'tab' => "\t",
                    'br' => "\n",
                    default => '',
                };
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'p') {
                $text .= "\n";
            }
        }

        $broken = libxml_get_last_error() !== false;
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $broken ? $this->fail(self::UNREADABLE) : $text;
    }

    /** Re-encodes a photo: upright, smaller, and without metadata such as location. */
    private function image(string $path): string
    {
        $size = @getimagesize($path);

        // Checked before decoding, which needs memory for every pixel.
        if ($size === false || config('ai.files.max_image_pixels') < $size[0] * $size[1]) {
            $this->fail($size === false ? self::UNREADABLE : 'This image is too large. Please use a smaller photo.');
        }

        $image = @imagecreatefromstring(File::get($path));

        if (! $image instanceof GdImage) {
            $this->fail(self::UNREADABLE);
        }

        $edge = config('ai.files.image_edge');
        $scale = min(1, $edge / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));

        // A white background, so transparent PNGs do not turn black.
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        // Cameras store rotation as metadata, which re-encoding drops.
        $orientation = $size[2] === IMAGETYPE_JPEG ? (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;

        if ($angle !== 0) {
            $canvas = imagerotate($canvas, $angle, 0);
        }

        ob_start();
        imagejpeg($canvas, null, 80);

        return base64_encode((string) ob_get_clean());
    }

    /** @return array{text: string} */
    private function text(string $text): array
    {
        $text = trim(str_replace("\f", "\n", mb_scrub($text)));

        if ($text === '') {
            $this->fail('We could not find any text in this document.');
        }

        if (mb_strlen($text) > config('ai.max_characters')) {
            $this->fail('This material is too long. The limit is '.number_format(config('ai.max_characters')).' characters.');
        }

        return ['text' => $text];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
