<?php

namespace App\Protocols;

use App\Utils\Helper;

class V2rayNG
{
    public $flag = 'v2rayng';
    private $servers;
    private $user;
    private bool $colonPorts;

    public function __construct($user, $servers, ?array $options = null)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->colonPorts = (bool)($options['colon_ports'] ?? false);
    }

    public function handle()
    {
        $uri = '';

        foreach ($this->servers as $server) {
            $protocol = $server['type'] === 'v2node' ? ($server['protocol'] ?? '') : $server['type'];
            if ($this->colonPorts && ($protocol === 'hysteria2'
                || ($protocol === 'hysteria' && (int)($server['version'] ?? 0) === 2))) {
                $server['mport'] = implode(',', array_map(static function (string $port): string {
                    $port = str_replace('-', ':', trim($port));
                    return str_contains($port, ':') ? $port : $port . ':' . $port;
                }, explode(',', (string)($server['mport'] ?? $server['port']))));
            }
            $uri .= Helper::buildUri($this->user['uuid'], $server);
        }
        return base64_encode($uri);
    }
}
