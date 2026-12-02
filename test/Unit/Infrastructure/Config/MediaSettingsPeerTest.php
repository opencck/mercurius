<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Config;

use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\MediaSettings;
use PHPUnit\Framework\TestCase;

/**
 * A model of a neighbour stands in a category of media by the shape of its name: the neighbour may be offline at start.
 *
 * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
 */
final class MediaSettingsPeerTest extends TestCase {
    public function testPeerRefIsAcceptedByShape(): void {
        $media = MediaSettings::fromEnv([
            'MEDIA_IMAGE_MODELS' => 'peer-north:openrouter:author/slug:free',
            'MEDIA_VOICE_MODELS' => 'peer-north:opus',
        ]);
        self::assertSame(['peer-north:openrouter:author/slug:free'], $media->models('image'));
        self::assertTrue(MediaSettings::voiceMaker('peer-north:opus'));
        self::assertTrue(MediaSettings::filmMaker('peer-north:veo'));
    }

    public function testBadPeerRefIsRefused(): void {
        $refused = [];
        foreach (['peer-north:a b', 'peer-:x', 'peer-north:'] as $bad) {
            try {
                MediaSettings::fromEnv(['MEDIA_IMAGE_MODELS' => $bad]);
            } catch (ConfigException) {
                $refused[] = $bad;
            }
        }
        self::assertSame(['peer-north:a b', 'peer-:x', 'peer-north:'], $refused);
    }
}
