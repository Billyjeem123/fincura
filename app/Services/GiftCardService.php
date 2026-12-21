<?php

namespace App\Services;

use App\Models\GiftCard;
use App\Models\GiftCardList;
use App\Models\TransactionLog;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class GiftCardService
{
    protected UploadService $uploadService;

    public function __construct(UploadService $uploadService)
    {
        $this->uploadService = $uploadService;
    }

    public function listSellableCards(array $filters = []): Collection|array
    {
        return \App\Models\GiftCardCategory::query()
            ->where('status', 'active')
            ->when(!empty($filters['search']), fn($q) => $q->where('name', 'like', '%' . $filters['search'] . '%'))
            ->get();
    }

    /**
     * Get sub-categories for a selected category.
     */
    public function getSubCategoriesByCategory(int $categoryId): Collection|array
    {
        return GiftCardList::query()
            ->where('category_id', $categoryId)
            ->where('status', 'active')
            ->get();
    }

    /**
     * Store a new gift card list.
     * @throws \Exception
     */
    public function store(array $data): GiftCardList
    {
        if (isset($data['logo'])) {
            $uploaded = $this->uploadService->processSingleImageUpload(['image' => $data['logo']]);
            $data['logo_path'] = $uploaded['path'];
        }

        return GiftCardList::create([
            'category_id' => $data['category_id'] ?? null,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'rate' => $data['rate'],
            'logo_path' => $data['logo_path'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);
    }

    /**
     * Update a gift card list item.
     * @throws \Exception
     */
    public function update(GiftCardList $giftCardList, array $data): GiftCardList
    {
        if (isset($data['logo'])) {
            $uploaded = $this->uploadService->processSingleImageUpload(['image' => $data['logo']]);
            $data['logo_path'] = $uploaded['path'];
        }

        $giftCardList->update([
            'category_id' => $data['category_id'] ?? $giftCardList->category_id,
            'name' => $data['name'] ?? $giftCardList->name,
            'rate' => $data['rate'] ?? $giftCardList->rate,
            'description' => $data['description'] ?? $giftCardList->description,
            'logo_path' => $data['logo_path'] ?? $giftCardList->logo_path,
            'status' => $data['status'] ?? $giftCardList->status,
        ]);

        return $giftCardList;
    }

    /**
     * Delete a gift card list item.
     */
    public function delete(GiftCardList $giftCardList): bool
    {
        return $giftCardList->delete();
    }

    /**
     * Sell a Gift card.
     */
    public function createGiftCard(array $data, $user): GiftCard
    {
        $giftCardType = GiftCardList::findOrFail($data['type_id']);

        if (isset($data['image'])) {
            $path = $data['image']->store('giftcards', 'public');
            $data['image_path'] = $path;
        }

        $evaluatedValue = $giftCardType->rate * $data['amount'];

        return GiftCard::create([
            'user_id' => $user->id,
            'type_id' => $data['type_id'],
            'country' => $data['country'],
            'value' => $data['amount'],
            'evaluated_value' => $evaluatedValue,
            'code' => $data['code'] ?? null,
            'image_path' => $data['image_path'] ?? null,
            'currency' => $data['currency'] ?? 'USD',
            'status' => 'pending',
        ]);
    }


    /**
     * Get all gift cards belonging to a user
     */
    public function getUserGiftCards($user, array $filters = []): Collection|array
    {
        $query = GiftCard::with('type')
            ->where('user_id', $user->id);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->latest()->get();
    }


    public function confirmPayment(GiftCard $giftCard): GiftCard
    {
        return DB::transaction(function () use ($giftCard) {
            $lockedGiftCard = GiftCard::whereKey($giftCard->id)->lockForUpdate()->firstOrFail();

            if ($lockedGiftCard->status !== 'pending') {
                throw new \RuntimeException('Gift card has already been processed.');
            }

            $lockedGiftCard->update(['status' => 'paid']);

            $wallet = Wallet::where('user_id', $lockedGiftCard->user_id)->lockForUpdate()->firstOrFail();

            $creditAmount = number_format((float) $lockedGiftCard->evaluated_value, 2, '.', '');
            $walletBalanceBefore = number_format((float) $wallet->amount, 2, '.', '');
            $walletBalanceAfter = bcadd($walletBalanceBefore, $creditAmount, 2);

            $wallet->amount = $walletBalanceAfter;
            $wallet->save();

            TransactionLog::create_transaction([
                'service_type'  => 'giftcard',
                'user_id'       => $lockedGiftCard->user_id,
                'amount'        => $creditAmount,
                'amount_before' => $walletBalanceBefore,
                'amount_after'  => $walletBalanceAfter,
                'status'        => 'successful',
                'wallet_id'     => $wallet->id,
                'provider'      => 'system',
                'type'          => 'credit',
                'description'   => "Gift card credited ₦{$creditAmount}",
            ]);

            return $lockedGiftCard->fresh();
        });
    }

}
