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
        $routes->add('telegram','/auth/telegram')->controller([Api::class,'telegram'])->methods(['GET']);
        $routes->add('login','/session')->controller([Api::class,'login'])->methods(['POST']);
        $routes->add('change_password','/.well-known/change-password')->controller([Api::class,'changePassword'])->methods(['GET']);
        $routes->add('mcp','/mcp/{budget}')->controller([Api::class,'mcp'])
            ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}']);
        // Accept a trailing slash directly. A redirect must never send a Bearer client to the proxy's HTTP origin.
        foreach (ApiV1::PATHS+['alias'=>'/api'] as $name=>$path) {
            $routes->add('api_'.$name,$path.'{slash}')->controller([Api::class,'v1'])
                ->defaults(['resource'=>$name==='alias'?'root':$name])
                ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}','id'=>'[a-zA-Z0-9_-]{1,160}','slash'=>'/?']);
        }
        $routes->add('api_missing','/api/v1/{path}')->controller([Api::class,'v1'])
            ->requirements(['path'=>'.+'])->defaults(['resource'=>'missing']);
        $routes->add('book','/api/{action}')->controller([Api::class,'call'])->methods(['POST']);
    }
}
