<?php

declare(strict_types=1);

namespace Ece2\HyperfExtSls;

class ConfigProvider
{
    public function __invoke(): array
    {
        return [
            'publish' => [
                [
                    'id' => 'sls.php',
                    'description' => 'SLS logger config',
                    'source' => __DIR__ . '/../publish/sls.php',
                    'destination' => BASE_PATH . '/config/autoload/sls.php',
                ],
            ],
        ];
    }
}
