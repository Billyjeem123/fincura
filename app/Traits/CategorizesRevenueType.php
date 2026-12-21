<?php

namespace App\Traits;

trait CategorizesRevenueType
{
    /**
     * Canonical service categories used throughout the revenue dashboard.
     * Keep this list identical to whatever the "Service Category" filter
     * dropdown offers in the blade view.
     */
    protected array $categoryLabels = [
        'airtime'     => 'Airtime',
        'data'        => 'Data',
        'electricity' => 'Electricity',
        'cable_tv'    => 'Cable TV',
        'betting'     => 'Betting',
        'education'   => 'Education',
        'other'       => 'Other',
    ];

    /**
     * Bucket a raw `type` column value (e.g. "Airtime Recharge",
     * "TV Subscription", "betting_fund") into one of our canonical
     * categories.
     */
    protected function categorize(string $type): string
    {
        $t = strtolower($type);

        return match (true) {
            str_contains($t, 'airtime')                              => 'airtime',
            str_contains($t, 'data')                                  => 'data',
            str_contains($t, 'electric') || str_contains($t, 'power') => 'electricity',
            str_contains($t, 'cable') || str_contains($t, 'tv')       => 'cable_tv',
            str_contains($t, 'bet') || str_contains($t, 'gaming')     => 'betting',
            str_contains($t, 'edu') || str_contains($t, 'school')     => 'education',
            default                                                   => 'other',
        };
    }

    /**
     * The set of `LIKE` keywords that map to a given category, so a query
     * can filter `type` down to just that category without loading every
     * row into PHP first. Keep this in lockstep with categorize() above —
     * same keywords, same category keys.
     */
    protected function keywordsForCategory(string $category): array
    {
        return match ($category) {
            'airtime'     => ['%airtime%'],
            'data'        => ['%data%'],
            'electricity' => ['%electric%', '%power%'],
            'cable_tv'    => ['%cable%', '%tv%'],
            'betting'     => ['%bet%', '%gaming%'],
            'education'   => ['%edu%', '%school%'],
            default       => [],
        };
    }
}
