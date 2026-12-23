<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Controller;

use Fuzzphony\Core\Fuzzphony;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** A search of the application itself, outside the admin: Fuzzphony's guards apply to it. */
final readonly class ShopController
{
    public function __construct(private Fuzzphony $fuzzphony) {}

    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse($this->fuzzphony->in('easyadmin_contact')->query($request->query->getString('query'))->get()->ids());
    }
}
