<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class ExportCarouselPdf
{
    /** @var list<string> */
    private const array CHROME_CANDIDATES = [
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome',
    ];

    public function __construct(
        private readonly BuildCarouselDeck $builder,
    ) {}

    /**
     * Render a carousel deck to a standalone PDF via headless Chromium if installed,
     * falling back cleanly to the print-ready HTML file.
     *
     * @param  array{title: string, aspect_ratio: string, theme: array{bg: string, fg: string, accent: string, font: string}, slides: list<array{index: int, kind: string, headline: string, body: string, stat: ?string}>}  $deck
     * @return array{format: string, path: string, bytes: int, chrome_used: bool}
     */
    public function export(array $deck): array
    {
        $dir = storage_path('app/goodform/carousels');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $slug = Str::slug($deck['title']) ?: 'carousel';
        $id = Str::uuid()->toString();
        $htmlPath = "{$dir}/{$slug}-{$id}.html";
        $pdfPath = "{$dir}/{$slug}-{$id}.pdf";

        file_put_contents($htmlPath, $this->builder->renderHtml($deck));

        $chrome = $this->findChromeBinary();
        if ($chrome !== null) {
            $result = Process::timeout(25)->run([
                $chrome,
                '--headless=new',
                '--disable-gpu',
                '--no-sandbox',
                '--print-to-pdf-no-header',
                "--print-to-pdf={$pdfPath}",
                "file://{$htmlPath}",
            ]);

            if ($result->successful() && is_file($pdfPath) && filesize($pdfPath) > 0) {
                return [
                    'format' => 'pdf',
                    'path' => $pdfPath,
                    'bytes' => (int) filesize($pdfPath),
                    'chrome_used' => true,
                ];
            }
        }

        return [
            'format' => 'html',
            'path' => $htmlPath,
            'bytes' => (int) filesize($htmlPath),
            'chrome_used' => false,
        ];
    }

    private function findChromeBinary(): ?string
    {
        $configured = env('GOODFORM_CHROME_BIN');
        if (is_string($configured) && $configured !== '' && is_executable($configured)) {
            return $configured;
        }

        foreach (self::CHROME_CANDIDATES as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
