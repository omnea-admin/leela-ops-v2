<?php

namespace Leela\Ops\Auth;

/** The two HTTP calls the SSO client needs. Replaceable in tests. */
interface HttpTransport
{
    /** @return array{status: int, body: array} form post, JSON answer (an unreadable body is an empty array) */
    public function postForm(string $url, array $form): array;

    /** @return array{status: int, body: array} */
    public function getJson(string $url, array $headers): array;
}
