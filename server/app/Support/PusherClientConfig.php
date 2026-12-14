<?php

declare(strict_types=1);

namespace App\Support;

/** Public socket settings the agent and the pages need to subscribe; never includes the secret. */
final class PusherClientConfig
{
    /** @return array{key: ?string, cluster: string, host: string, port: int, tls: bool} */
    public static function toArray(): array
    {
        $pusher = config('broadcasting.connections.pusher');
        $options = $pusher['options'] ?? [];
        $cluster = $options['cluster'] ?? 'mt1';
        $host = (string) ($options['host'] ?? '');

        return [
            'key' => $pusher['key'] ?? null,
            // pusher-js insists on a cluster even when host is set.
            'cluster' => $cluster,
            // Hosted Pusher serves websockets from ws-<cluster>, not the api-<cluster> REST host.
            'host' => $host === '' || str_ends_with($host, '.pusher.com') ? "ws-{$cluster}.pusher.com" : $host,
            'port' => (int) ($options['port'] ?? 443),
            'tls' => ($options['scheme'] ?? 'https') === 'https',
        ];
    }
}
