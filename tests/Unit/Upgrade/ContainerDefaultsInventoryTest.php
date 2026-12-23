<?php

namespace Tests\Unit\Upgrade;

use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\StatementDownloadOutcome;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SourceClassScan;

/**
 * The methods the container may call with injected arguments (constructors,
 * handle(), __invoke() and controller actions) that have a parameter typed
 * with a class or interface and defaulting to null. Laravel 11's container
 * built such a parameter whenever it could; later lines pass null. So each one
 * is decided before it exists: a new one fails here until it is.
 *
 * The one decided entry is the last parameter of StatementDownloadOutcome's
 * private constructor. That value object is built only by its own static
 * constructors (accepted(), refused(), error(), failed()), never by the
 * container, so the framework line makes no difference to it.
 *
 * Found by reflection over every class under src/; no method is called.
 */
class ContainerDefaultsInventoryTest extends TestCase
{
    use SourceClassScan;

    #[Test]
    public function the_container_called_parameters_with_a_null_class_default_are_exactly_the_decided_one(): void
    {
        $this->assertSame(
            [[
                'class' => StatementDownloadOutcome::class,
                'method' => '__construct',
                'visibility' => 'private',
                'parameter' => 'error',
                'position' => 4,
                'type' => PlaidError::class,
            ]],
            self::containerCalledParametersWithNullClassDefaults(),
            'every constructor, handle(), __invoke() and controller action with a null-defaulting class parameter is one decided for the upgrade',
        );
    }

    #[Test]
    public function the_scan_covers_every_source_class(): void
    {
        $this->assertSame(
            array_values(self::sourceClassFiles()),
            self::sourceClasses(),
            'the inventory reflects over every class file under src/',
        );
        $this->assertNotEmpty(self::sourceClassFiles(), 'fixture sanity: src/ has classes');
    }
}
