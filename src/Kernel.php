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
        $routes->add('icon_png','/icons/{token}.png')->controller([Api::class,'iconPng'])->methods(['GET'])
            ->requirements(['token'=>'[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}']);
        $routes->add('telegram','/auth/telegram')->controller([Api::class,'telegram'])->methods(['GET']);
        $routes->add('login','/session')->controller([Api::class,'login'])->methods(['POST']);
        $routes->add('change_password','/.well-known/change-password')->controller([Api::class,'changePassword'])->methods(['GET']);
        $routes->add('mcp','/mcp/{budget}{slash}')->controller([Api::class,'mcp'])
            ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}','slash'=>'/?']);
        foreach (['resource'=>'/.well-known/oauth-protected-resource/mcp/{budget}',
            'metadata'=>'/.well-known/oauth-authorization-server','authorize'=>'/oauth/authorize',
            'register'=>'/oauth/register','token'=>'/oauth/token','revoke'=>'/oauth/revoke'] as $name=>$path) {
            $routes->add('oauth_'.$name,$path)->controller([Api::class,'oauth'])->defaults(['endpoint'=>$name])
                ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}'])
                ->methods([in_array($name,['register','token','revoke'],true)?'POST':'GET']);
        }
        // Accept a trailing slash directly. A redirect must never send a Bearer client to the proxy's HTTP origin.
        foreach (ApiV1::PATHS+['alias'=>'/api'] as $name=>$path) {
            $routes->add('api_'.$name,$path.'{slash}')->controller([Api::class,'v1'])
                ->defaults(['resource'=>$name==='alias'?'root':$name])
                ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}','id'=>'[a-zA-Z0-9_-]{1,160}','slash'=>'/?']);
        }
        $routes->add('api_missing','/api/v1/{path}')->controller([Api::class,'v1'])
            ->requirements(['path'=>'.+'])->defaults(['resource'=>'missing']);
        $routes->add('download','/api/exports/{budget}/{id}')->controller([Api::class,'download'])->methods(['GET'])
            ->requirements(['budget'=>'[a-zA-Z0-9_-]{1,128}','id'=>'[a-f0-9-]{36}']);
        $routes->add('debt_peer','/api/debt-peer')->controller([Api::class,'debtPeer'])->methods(['POST']);
        $routes->add('book','/api/{action}')->controller([Api::class,'call'])->methods(['POST']);
    }
}
