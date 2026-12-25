<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\Gateway;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ShopController
{
    public function __construct(
        private Gateway $gateway,
    ) {
    }

    #[Route(path: '/shop/order', name: 'shop_order', methods: [Request::METHOD_POST])]
    public function order(Request $request): Response
    {
        $this->gateway->charge($request->request->getString('card'), $request->request->getString('email'));
    }

    #[Route(path: '/shop/stock', name: 'shop_stock')]
    public function stock(): Response
    {
        throw new LogicException('The stock is negative');
    }
}
