<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Media\VoiceprintService;
use OpenCCK\Infrastructure\Services\ServiceModules;
use OpenCCK\Test\Support\FakeHttpClient;

final class VoiceprintServiceTest extends AsyncTestCase {
    /** spec: brief/internet.md#сервис-voiceprint-без-настройки — the owner turns the voices off without stopping the module */
    public function testTheOwnerTurnsTheVoicesOffWhileTheModuleAnswers(): void {
        $client = new HttpClient(new FakeHttpClient(['http://voiceprint:8000/health' => [200, [], '{"status":"ok"}']]), []);
        $modules = new ServiceModules($client);
        $modules->add(VoiceprintService::MODULE, 'http://voiceprint:8000', 'token-0123456789abcdef');
        $modules->check();
        self::assertTrue((new VoiceprintService($client, $modules))->up());

        $on = true;
        $service = new VoiceprintService($client, $modules, static function () use (&$on): bool {
            return $on;
        });
        self::assertTrue($service->up());
        $on = false;
        self::assertFalse($service->up(), 'turned off: nothing tells the voices apart');
        self::assertTrue($modules->up(VoiceprintService::MODULE), 'the module itself still answers');
    }

    public function testTheSettingTurnsTheVoicesOffOnlyByItsWord(): void {
        self::assertTrue(VoiceprintService::enabledBy(null));
        self::assertTrue(VoiceprintService::enabledBy(''));
        self::assertTrue(VoiceprintService::enabledBy('on'));
        self::assertFalse(VoiceprintService::enabledBy('off'));
        self::assertFalse(VoiceprintService::enabledBy(' OFF '));
    }
}
