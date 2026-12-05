<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Analytics\PublicationContentType;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;

enum BrainFormat: string
{
    case Video = 'video';
    case Reel = 'reel';
    case Carousel = 'carousel';
    case Story = 'story';
    case Image = 'image';
    case Tweet = 'tweet';
    case Livestream = 'livestream';
    case Ad = 'ad';
    case Collaboration = 'collaboration';

    public function analyticsType(Platform $platform): ?PublicationContentType
    {
        return match ($this) {
            self::Video => $platform === Platform::YouTube ? PublicationContentType::Short : PublicationContentType::Video,
            self::Reel => PublicationContentType::Reel,
            self::Carousel => PublicationContentType::Carousel,
            self::Story => PublicationContentType::Story,
            self::Image => PublicationContentType::Image,
            self::Tweet => PublicationContentType::Text,
            self::Livestream, self::Ad, self::Collaboration => null,
        };
    }

    public function draftType(Platform $platform): ContentType
    {
        if ($this === self::Story && ContentType::InstagramStory->isCompatibleWith($platform)) {
            return ContentType::InstagramStory;
        }

        if ($this === self::Reel && ContentType::InstagramReel->isCompatibleWith($platform)) {
            return ContentType::InstagramReel;
        }

        if ($this === self::Reel && $platform === Platform::Facebook) {
            return ContentType::FacebookReel;
        }

        return ContentType::defaultFor($platform);
    }
}
