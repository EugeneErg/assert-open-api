<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use ArrayObject;
use EugeneErg\AssertHttp\Attributes\Responds;
use EugeneErg\AssertHttp\Attributes\Status;

/**
 * Actions as an application writes them, to be described and never called.
 */
final class OrderController extends Controller
{
    /**
     * Shows an order.
     *
     * Only of the customer signed in.
     *
     * @throws Missing
     * @throws Taken|Vanished
     */
    public function show(int $page, OrderView $view, ?ShowOrder $order): OrderView
    {
        return match ($page) {
            1 => $view,
            2 => throw new Missing(),
            3 => throw new Taken(),
            default => $order === null ? throw new Vanished() : new OrderView($order->id),
        };
    }

    #[Responds(OrderView::class, 201)]
    #[Responds(status: 202)]
    public function upload(Upload $upload): mixed
    {
        return $upload;
    }

    #[Status(204)]
    public function delete(): void {}

    /**
     * @return ArrayObject<int, int>
     */
    public function legacy(): ArrayObject
    {
        return new ArrayObject();
    }

    public function undeclared(): mixed
    {
        return null;
    }

    public function nullable(int $id): ?OrderView
    {
        return $id === 0 ? null : new OrderView($id);
    }

    /**
     * @throws Statusless
     */
    public function statusless(): OrderView
    {
        throw new Statusless();
    }
}
