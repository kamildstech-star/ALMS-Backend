<?php

namespace Tests\Feature;

use App\Http\Resources\ApiPage;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    public function test_paginated_response_contains_items_and_totals(): void
    {
        $page = new LengthAwarePaginator([['id' => 3]], 3, 2, 2);

        $this->assertSame([
            'data' => [['id' => 3]],
            'meta' => ['current_page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2],
        ], ApiPage::response($page)->getData(true));
    }
}
