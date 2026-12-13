<?php
/**
 * configuration for routing and engine dependency injection
 */
$config = [
    'engine' => [
        ZK\Persistence\ArtworkStore::class =>    ZK\Persistence\Impl\ArtworkImpl::class,
        ZK\Persistence\DJStore::class =>         ZK\Persistence\Impl\DJImpl::class,
        ZK\Persistence\ChartStore::class =>      ZK\Persistence\Impl\ChartImpl::class,
        ZK\Persistence\EditorStore::class =>     ZK\Persistence\Impl\EditorImpl::class,
        ZK\Persistence\LibraryStore::class =>    ZK\Persistence\Impl\LibraryImpl::class,
        ZK\Persistence\PlaylistStore::class =>   ZK\Persistence\Impl\PlaylistImpl::class,
        ZK\Persistence\ReviewStore::class =>     ZK\Persistence\Impl\ReviewImpl::class,
        ZK\Persistence\UserStore::class =>       ZK\Persistence\Impl\UserImpl::class,
        ZK\Persistence\UserAuth::class =>        ZK\Persistence\Impl\UserAuthImpl::class,
    ],
    'router' => [
        'class' => ZK\Engine\Router::class,
        'routes' => [
            [
                'pattern' => '#^(?<basepath>/api/v(?<version>\d+(?:\.\d+)*)/)(?<path>(?<type>\w+).*)$#',
                'dispatcher' => ZK\API\ApiDispatcher::class,
                'attributes' => [ 'versionRegexp' => '#(?<=/api/v)\d+(?:\.\d+)*(?=/)#' ],
            ],
            [
                'pattern' => '#^(?<basepath>/(?:css|js)/.+)-\d+\.(?<type>css|js|map|src\.js|xslt)$#',
                'dispatcher' => ZK\Engine\AssetMinifier::class,
                'attributes' => [ 'basedir' => '/assets' ],
            ],
            [
                'pattern' => '#^(?<basepath>/.+)\.(?<type>md)$#',
                'dispatcher' => ZK\Engine\MarkdownHandler::class,
            ],
            [
                'pattern' => '#^/tag/(?<tag>\d+)$#',
                'dispatcher' => ZK\Engine\Redirector::class,
                'attributes' => [
                    'redirect' => '/?action=search&s=byAlbumKey&n=%tag%',
                    'code' => 302,
                ],
            ],
            [
                'pattern' => '#^/zkrss\.php$#',
                'dispatcher' => ZK\Engine\AppDispatcher::class,
                'attributes' => [ 'target' => 'rss' ],
            ],
            [
                'pattern' => '#^/ssoLogin\.php$#',
                'dispatcher' => ZK\Engine\AppDispatcher::class,
                'attributes' => [ 'target' => 'sso' ],
            ],
            [
                'pattern' => '#^/(?:index\.php)?$#',
                'dispatcher' => ZK\Engine\AppDispatcher::class,
            ],
        ],
    ],
];
