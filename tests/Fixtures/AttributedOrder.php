<?php

declare(strict_types=1);

namespace Fomvasss\Visits\Tests\Fixtures;

use Fomvasss\Visits\Concerns\HasVisitAttribution;
use Fomvasss\Visits\Concerns\HasVisits;
use Fomvasss\Visits\Contracts\StoresVisitAttribution;
use Illuminate\Database\Eloquent\Model;

class AttributedOrder extends Model implements StoresVisitAttribution
{
    use HasVisits;
    use HasVisitAttribution;

    protected $table = 'test_orders';

    protected $guarded = ['id'];

    protected array $visitAttributionEvents = ['order.placed'];
}
