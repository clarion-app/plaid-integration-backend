<?php

namespace Tests\Feature\Assistant;

use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use Dedoc\Scramble\Scramble;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * The offering rule is registered exactly once on the default Scramble
 * configuration of each application, however many applications one process
 * builds and however often the provider boots.
 */
class TransformerRegistrationTest extends TestCase
{
    use GeneratesApiDescription;

    /** Registered AssistantOffering instances as the accessor reports them. */
    private function viaAccessor(): int
    {
        return count(array_filter(
            Scramble::configure()->documentTransformers->all(),
            fn ($transformer) => $transformer instanceof AssistantOffering
        ));
    }

    /**
     * Registered instances counted in the raw append list as well, because
     * all() removes loosely-equal duplicates and would hide a second one.
     */
    private function viaRawList(): int
    {
        $appends = (new ReflectionProperty(\Dedoc\Scramble\Configuration\DocumentTransformers::class, 'appends'))
            ->getValue(Scramble::configure()->documentTransformers);

        return count(array_filter($appends, fn ($transformer) => $transformer instanceof AssistantOffering));
    }

    private function assertRegisteredOnce(string $label): void
    {
        $this->assertSame(1, $this->viaAccessor(), "[$label] AssistantOffering instances in documentTransformers->all()");
        $this->assertSame(1, $this->viaRawList(), "[$label] AssistantOffering instances in the raw registrations");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function it_is_registered_once_in_each_of_two_applications_and_after_a_second_boot(string $order): void
    {
        $this->useBootOrder($order);
        $this->assertRegisteredOnce("$order, first application");

        $this->useBootOrder($order);
        $this->assertRegisteredOnce("$order, second application");

        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertNotNull($provider, "[$order] the package provider is not loaded");
        $provider->boot();
        $this->assertRegisteredOnce("$order, after boot() ran twice");
    }
}
