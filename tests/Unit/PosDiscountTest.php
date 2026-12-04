<?php

use App\Support\PosDiscount;

test('allocating a near full order discount never subtracts more than a line is worth', function () {
    [$total, $allocations] = PosDiscount::allocate(.03, 'percentage', 90, [.01, .01, .01]);
    expect($total)->toBe(.03)->and($allocations)->toBe([.01, .01, .01]);
});
