<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\FixedPart;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolSearch;
use OpenCCK\App\Agent\Tool\ToolSearchTool;
use OpenCCK\App\Service\CorePrompt;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * What every request carries has a ceiling: a tool or a text that swells it fails here, not in the owner's bill.
 *
 * spec: brief/agent-loop.md#потолок-постоянной-части
 */
final class FixedPartTest extends TestCase {
    /** characters of all tools in sight with the bridge and its listing, in Russian */
    private const TOOLS_MAX = 50_000;
    private const PROMPT_MAX = 6_000;
    private const ABOUT_MAX = 1_050;
    private const PARAMETER_MAX = 360;
    private const LINE_MAX = 160;

    /** @return list<ToolDefinition> the tools of the application, built without what they work with: only their texts */
    private static function definitions(): array {
        $root = dirname(__DIR__, 4) . '/src/';
        $found = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . 'App', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if (!str_ends_with($path, 'Tool.php')) {
                continue;
            }
            $name = 'OpenCCK\\' . str_replace('/', '\\', substr($path, 0, -4));
            if (!class_exists($name) || !is_subclass_of($name, Tool::class) || $name === ToolSearchTool::class) {
                continue;
            }
            $class = new \ReflectionClass($name);
            if ($class->isAbstract()) {
                continue;
            }
            $tool = $class->newInstanceWithoutConstructor();
            try {
                foreach ($class->getProperties() as $property) {
                    $type = $property->getType();
                    if ($property->isStatic() || $property->isInitialized($tool) || !$type instanceof \ReflectionNamedType) {
                        continue;
                    }
                    match (true) {
                        $type->getName() === 'array' => $property->setValue($tool, []),
                        $type->getName() === 'int' => $property->setValue($tool, 1),
                        $type->getName() === 'bool' => $property->setValue($tool, true),
                        $type->getName() === \Closure::class => $property->setValue($tool, static fn(): array => []),
                        $type->allowsNull() => $property->setValue($tool, null),
                        default => null,
                    };
                }
                $definition = $tool->definition();
            } catch (\Error) {
                // its texts come from what it works with: peers, media settings, MCP servers
                continue;
            }
            $found[$definition->name] = $definition;
        }
        return array_values($found);
    }

    public function testTheToolsInSightFitTheCeiling(): void {
        $all = self::definitions();
        self::assertGreaterThan(65, count($all), 'the tools are found');
        $seen = (new ToolSearch(static fn(string $model): int => 1_000_000, deferred: ToolSearch::DEFERRED))->assemble($all, 'm');

        self::assertLessThanOrEqual(self::TOOLS_MAX, FixedPart::chars($seen), 'the heaviest: ' . json_encode(FixedPart::heaviest($seen, 5), JSON_THROW_ON_ERROR));
        self::assertLessThanOrEqual(self::PROMPT_MAX, mb_strlen(CorePrompt::text()));
        foreach ($seen as $tool) {
            if (in_array($tool->name, ToolSearch::BRIDGE, true)) {
                continue;
            }
            self::assertLessThanOrEqual(self::ABOUT_MAX, mb_strlen($tool->description), $tool->name . ': the details go to its help or to self_info');
            $parameters = $tool->parameters;
            array_walk_recursive($parameters, static function (mixed $value, int|string $key) use ($tool): void {
                if ($key === 'description' && is_string($value)) {
                    self::assertLessThanOrEqual(self::PARAMETER_MAX, mb_strlen($value), $tool->name . ': ' . mb_substr($value, 0, 60));
                }
            });
        }
    }

    public function testEveryDeferredToolHasItsLine(): void {
        foreach (ToolSearch::DEFERRED as $name) {
            $line = t('tool.line.' . $name);
            self::assertNotSame('tool.line.' . $name, $line, $name);
            self::assertLessThanOrEqual(self::LINE_MAX, mb_strlen($line), $name);
        }
    }

    public function testTheHeaviestComeFirst(): void {
        $tools = [new ToolDefinition('a', 'x', []), new ToolDefinition('b', str_repeat('x', 50), []), new ToolDefinition('c', str_repeat('x', 20), [])];

        self::assertSame(['b', 'c'], array_keys(FixedPart::heaviest($tools, 2)));
        self::assertSame(FixedPart::chars($tools), array_sum(FixedPart::heaviest($tools, 9)));
    }
}
