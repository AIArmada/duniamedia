<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\Cart\Support\CartMoney;
use App\Features\Identity\Api\ManagesParties;
use App\Features\Sales\Models\Enquiry;
use App\Features\Sales\Models\Quote;
use App\Features\Sales\Models\QuoteLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RequestQuote
{
    public function __construct(private ManagesParties $parties) {}

    /**
     * @param  array{name: string, email?: string|null, phone?: string|null, company?: string|null}  $buyer
     * @param  list<array{product_id: string, name: string, unit_code: ?string, unit_price: float, quantity: int, rate_entry_id: ?string}>  $lines
     * @param  list<string>  $addons
     * @param  array<string, mixed>  $campaign
     */
    public function handle(
        array $buyer,
        string $sellerPartyId,
        string $subject,
        ?string $brief,
        array $lines,
        array $addons = [],
        array $campaign = [],
    ): string {
        $subtotal = 0;
        $allPublic = true;
        $amounts = [];

        foreach ($lines as $index => $line) {
            $quantity = $line['quantity'];
            $price = $line['unit_price'];

            if ($quantity < 1 || $quantity > 2147483647 || ! is_finite($price) || $price < 0 || $price >= 10000000000000000) {
                throw new InvalidArgumentException('Quote line quantity or price is outside the supported range.');
            }

            $minor = CartMoney::minorFromDecimal((string) $price, 'MYR');

            if ($minor > intdiv(999999999999999999 - $subtotal, $quantity)) {
                throw new InvalidArgumentException('Quote subtotal exceeds the supported integer range.');
            }

            $total = $minor * $quantity;
            $subtotal += $total;
            $allPublic = $allPublic && $minor > 0;
            $amounts[$index] = [
                'unit_price' => CartMoney::decimalFromMinor($minor, 'MYR'),
                'line_total' => CartMoney::decimalFromMinor($total, 'MYR'),
            ];
        }

        return DB::transaction(function () use ($buyer, $sellerPartyId, $subject, $brief, $lines, $addons, $campaign, $allPublic, $subtotal, $amounts): string {
            $buyerPartyId = $this->parties->createWithContact($buyer);

            $enquiry = Enquiry::query()->create([
                'requester_party_id' => $buyerPartyId->value,
                'source' => 'quote_builder',
                'subject' => $subject,
                'brief' => $brief,
                'status' => 'new',
                'consent_at' => now(),
                'metadata' => ['addons' => $addons, 'campaign' => $campaign + ['lines' => $lines]],
            ]);

            $reference = 'DM-'.now()->format('ymd').'-'.strtoupper(Str::random(6));

            $quote = Quote::query()->create([
                'enquiry_id' => $enquiry->id,
                'seller_party_id' => $sellerPartyId,
                'buyer_party_id' => $buyerPartyId->value,
                'quote_number' => $reference,
                'currency_code' => 'MYR',
                'status' => 'requested',
                'price_visibility' => 'private',
                'notes' => 'Indicative only; subject to media-owner confirmation.',
                'valid_until' => now()->addDays(14)->toDateString(),
                'subtotal_amount' => $allPublic ? CartMoney::decimalFromMinor($subtotal, 'MYR') : '0.00',
            ]);

            $records = [];
            $now = now();

            foreach ($lines as $index => $line) {
                $records[] = [
                    'id' => (string) Str::uuid7(),
                    'quote_id' => $quote->id,
                    'product_id' => $line['product_id'],
                    'kind' => 'media',
                    'description' => $line['name'],
                    'unit_code' => $line['unit_code'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $amounts[$index]['unit_price'],
                    'line_total' => $amounts[$index]['line_total'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($addons as $addon) {
                $records[] = [
                    'id' => (string) Str::uuid7(),
                    'quote_id' => $quote->id,
                    'product_id' => null,
                    'kind' => 'addon',
                    'description' => $addon,
                    'unit_code' => null,
                    'quantity' => 1,
                    'unit_price' => 0,
                    'line_total' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                QuoteLine::query()->insert($chunk);
            }

            return $reference;
        });
    }
}
