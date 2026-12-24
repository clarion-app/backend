<?php

namespace ClarionApp\Backend\Tests\Unit\Upgrade;

use ClarionApp\Backend\Models\AppPackage;
use ClarionApp\Backend\Models\ComposerPackage;
use ClarionApp\Backend\Models\NodeRegistry;
use ClarionApp\Backend\Models\NpmPackage;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ids this package generates are random version 4 UUIDs, and stay so on
 * every framework line it supports: not the time-ordered (COMB) ids, and not
 * version 7.
 *
 * Two kinds of id are drawn here:
 * - the bridge's `creating` hook, which gives every replicated model without
 *   an id one from `Str::uuid()` (the bridged models this harness can load,
 *   on a plain instance, with a model event dispatcher and no app);
 * - `\Str::uuid()` itself, the generator the node-id command and the chain
 *   setup in `SystemController::create()` call. Neither is run here: the
 *   first rewrites the host's `.env`, the second creates a chain, streams
 *   and config changes.
 */
class GeneratedIdsTest extends TestCase
{
    private const DRAWS = 50;

    private ?DispatcherContract $previousDispatcher = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The bridge trait refers to the global `Str` alias, which a host
        // app registers; this harness has no app, so register it here.
        if (! class_exists('Str', false)) {
            class_alias(Str::class, 'Str');
        }

        $this->previousDispatcher = Model::getEventDispatcher();
        Model::setEventDispatcher(new Dispatcher());
        // Boot the models again so their listeners land on this dispatcher.
        Model::clearBootedModels();
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();

        if ($this->previousDispatcher === null) {
            Model::unsetEventDispatcher();
        } else {
            Model::setEventDispatcher($this->previousDispatcher);
        }
        Model::clearBootedModels();

        parent::tearDown();
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function bridgedModels(): array
    {
        return [
            'NodeRegistry' => [NodeRegistry::class],
            'AppPackage' => [AppPackage::class],
            'NpmPackage' => [NpmPackage::class],
            'ComposerPackage' => [ComposerPackage::class],
        ];
    }

    /**
     * @param class-string<Model> $class
     */
    #[DataProvider('bridgedModels')]
    public function test_the_bridge_gives_a_new_model_a_random_version_4_id(string $class): void
    {
        $ids = [];
        for ($i = 0; $i < self::DRAWS; $i++) {
            $model = new $class();
            $this->assertEmpty($model->getAttribute('id'), 'precondition: a new model has no id');

            $this->fireCreating($model);

            $id = $model->getAttribute('id');
            $this->assertIsString($id, "{$class}'s creating hook sets a string id");
            $ids[] = $id;
        }

        $this->assertRandomVersion4($ids);
    }

    public function test_the_bridge_keeps_an_id_the_model_already_has(): void
    {
        $model = new NodeRegistry(['id' => 'node-given-id']);

        $this->fireCreating($model);

        $this->assertSame('node-given-id', $model->getAttribute('id'));
    }

    public function test_the_generator_the_node_id_and_chain_setup_call_draws_random_version_4_ids(): void
    {
        $ids = [];
        for ($i = 0; $i < self::DRAWS; $i++) {
            $ids[] = (string) \Str::uuid();
        }

        $this->assertRandomVersion4($ids);
    }

    /**
     * Fires the model's own `creating` event, as `save()` does before its
     * insert, so the listener the bridge registered at boot runs.
     */
    private function fireCreating(Model $model): void
    {
        $fire = new \ReflectionMethod($model, 'fireModelEvent');
        $result = $fire->invoke($model, 'creating');

        $this->assertNotFalse($result, 'the creating event is not halted');
    }

    /**
     * @param list<string> $ids
     */
    private function assertRandomVersion4(array $ids): void
    {
        $this->assertCount(self::DRAWS, $ids);
        $this->assertCount(self::DRAWS, array_unique($ids), 'every draw is a different id');

        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                $id,
                "{$id} is a lower-case UUID string"
            );
            $this->assertSame('4', $id[14], "{$id} is version 4");
            $this->assertContains($id[19], ['8', '9', 'a', 'b'], "{$id} has the RFC 4122 variant");
        }

        // Time-ordered ids start with a 48-bit clock reading: microseconds in
        // the COMB ids, milliseconds in version 7. Its top 32 bits only move
        // every 65 ms (COMB) or 65 s (version 7), so ids drawn one after
        // another share them, even when the low bits have moved on between
        // draws; two random ids share them once in 2^32 pairs.
        for ($i = 1; $i < count($ids); $i++) {
            $this->assertNotSame(
                $this->first32Bits($ids[$i - 1]),
                $this->first32Bits($ids[$i]),
                "draws {$ids[$i - 1]} and {$ids[$i]} share their first 32 bits, as time-ordered ids do"
            );
        }
    }

    private function first32Bits(string $id): string
    {
        return substr($id, 0, 8);
    }
}
