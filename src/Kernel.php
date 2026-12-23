<?php
declare(strict_types=1);

namespace Drengi;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['http_method_override'=>false, 'handle_all_throwables'=>true]);
        $container->services()->set(Api::class)->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('login','/session')->controller([Api::class,'login'])->methods(['POST']);
        $routes->add('api_budget',Api::BUDGET_PATH)->controller([Api::class,'budget'])
            ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}'])->methods(['GET']);
        $routes->add('book','/api/{action}')->controller([Api::class,'call'])->methods(['POST']);
    }
}
