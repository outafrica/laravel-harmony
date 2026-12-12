<?php

namespace App;

use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a request to the companion that runs a module in another language.
 *
 * The session cookie passes through untouched. This route must stay outside the
 * "web" group, so PHP never opens the session that the companion is using.
 */
class ForwardToModule
{
    /** Headers that describe one connection, or that only this host may set. */
    private const DROP = [
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'te', 'trailer',
        'transfer-encoding', 'upgrade', 'host', 'content-length', 'forwarded', 'expect',
    ];

    public function __invoke(Request $request, int $port): StreamedResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            if (! in_array($name, self::DROP, true) && ! str_starts_with($name, 'x-forwarded-') && ! str_starts_with($name, 'x-module-')) {
                $headers[$name] = $values;
            }
        }
        $headers['host'] = $request->getHttpHost();
        $headers['x-forwarded-for'] = $request->ip();
        $headers['x-forwarded-host'] = $request->getHttpHost();
        $headers['x-forwarded-proto'] = $request->getScheme();
        $headers['x-forwarded-port'] = (string) $request->getPort();

        $response = (new Client)->request($request->getMethod(), "http://127.0.0.1:{$port}".$request->getRequestUri(), [
            'headers' => $headers,
            'body' => $request->getContent(true),
            'stream' => true,
            'http_errors' => false,
            'allow_redirects' => false,
            'decode_content' => false,
        ]);

        $streamed = new StreamedResponse(function () use ($response) {
            $body = $response->getBody();
            while (! $body->eof()) {
                echo $body->read(8192);
                flush();
            }
        }, $response->getStatusCode());
        $streamed->headers->remove('cache-control');
        foreach ($response->getHeaders() as $name => $values) {
            if (! in_array(strtolower($name), self::DROP, true)) {
                $streamed->headers->set($name, $values);
            }
        }

        return $streamed;
    }
}
