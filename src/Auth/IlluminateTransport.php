<?php

namespace Leela\Ops\Auth;

use Illuminate\Http\Client\Factory;

final class IlluminateTransport implements HttpTransport
{
    public function __construct(private ?Factory $http = null)
    {
        $this->http ??= new Factory;
    }

    public function postForm(string $url, array $form): array
    {
        $r = $this->http->timeout(10)->acceptJson()->asForm()->post($url, $form);

        return ['status' => $r->status(), 'body' => $r->json() ?? []];
    }

    public function getJson(string $url, array $headers): array
    {
        $r = $this->http->timeout(10)->acceptJson()->withHeaders($headers)->get($url);

        return ['status' => $r->status(), 'body' => $r->json() ?? []];
    }
}
