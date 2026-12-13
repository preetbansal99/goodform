<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Dto\MediaItem;
use App\Models\Media;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class RenderChatSlide
{
    public static function make(Workspace $workspace, string $text, int $number, int $total, int $height = 1350): array
    {
        $font = collect(['/System/Library/Fonts/Supplemental/Arial Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf'])->first(fn ($path) => is_readable($path));
        abort_unless($font && function_exists('imagettftext'), 503, 'Slide rendering needs GD and a TrueType font.');
        $canvas = imagecreatetruecolor(1080, $height);
        $paper = imagecolorallocate($canvas, 32, 36, 32);
        $ink = imagecolorallocate($canvas, 251, 245, 230);
        $accent = imagecolorallocate($canvas, 236, 164, 119);
        imagefill($canvas, 0, 0, $paper);
        imagefilledrectangle($canvas, 76, 82, 76 + (int) (928 * $number / $total), 92, $accent);
        imagettftext($canvas, 24, 0, 76, 165, $ink, $font, sprintf('%02d   /   %02d', $number, $total));
        for ($size = $number === 1 ? 70 : 55; $size >= 21; $size -= 2) {
            $lines = [''];
            foreach (preg_split('/\s+/u', trim($text)) as $word) {
                $last = array_key_last($lines);
                $next = trim($lines[$last].' '.$word);
                if ($lines[$last] !== '' && imagettfbbox($size, 0, $font, $next)[2] > 928) {
                    $lines[] = $word;
                } else {
                    $lines[$last] = $next;
                }
            }
            $spacing = (int) ($size * 1.76);
            if (count($lines) * $spacing <= $height - 350 && collect($lines)->every(fn ($line) => imagettfbbox($size, 0, $font, $line)[2] <= 928)) {
                break;
            }
        }
        if ($size < 21) {
            throw ValidationException::withMessages(['slides' => 'The slide text is too long to fit. Ask for a shorter version.']);
        }
        foreach ($lines as $i => $line) {
            imagettftext($canvas, $size, 0, 76, (int) (($height - count($lines) * $spacing) / 2 + ($i + 1) * $spacing), $ink, $font, $line);
        }
        imagefilledrectangle($canvas, 76, $height - 86, 1004, $height - 83, $accent);
        $path = tempnam(sys_get_temp_dir(), 'gfslide');
        try {
            if (! imagejpeg($canvas, $path, 94)) {
                throw new \RuntimeException('Could not render the slide.');
            }
            $row = $workspace->addMediaFromPath($path, "slide-{$number}.jpg", Media::COLLECTION_UPLOADS, ['slide_text' => $text], mimeType: 'image/jpeg');

            DB::afterRollBack(fn () => Storage::delete($row->path));

            return MediaItem::fromMedia($row)->toArray();
        } finally {
            unlink($path);
        }
    }
}
