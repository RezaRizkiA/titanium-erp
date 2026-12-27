<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use Carbon\CarbonInterface;

final readonly class StockLedgerEntryData
{
    public function __construct(
        public int $warehouseId,
        public int $productId,
        public StockMovementType $movementType,
        public int $quantityDelta,
        public ?string $unitCost,
        public string $referenceType,
        public int $referenceId,
        public string $referenceNumber,
        public int $actorId,
        public ?string $notes = null,
        public ?string $fallbackUnitCost = null,
        public ?CarbonInterface $occurredAt = null,
    ) {}
}
