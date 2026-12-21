<?php

namespace App\Traits;

trait HasAddressVerification
{
    /**
     * Get a list of 12 realistic street addresses across Lagos & Ibadan.
     */
    protected function getPresetAddresses(): array
    {
        return [
            // Lagos
            [
                'address'     => '14 Allen Avenue, Ikeja',
                'line1'       => '14 Allen Avenue',
                'city'        => 'Ikeja',
                'state'       => 'Lagos',
                'postal_code' => '100271',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '8 Isaac John Street, GRA, Ikeja',
                'line1'       => '8 Isaac John Street, GRA',
                'city'        => 'Ikeja',
                'state'       => 'Lagos',
                'postal_code' => '100271',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '25 Admiralty Way, Lekki Phase 1',
                'line1'       => '25 Admiralty Way, Lekki Phase 1',
                'city'        => 'Lekki',
                'state'       => 'Lagos',
                'postal_code' => '105102',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '102 Ahmadu Bello Way, Victoria Island',
                'line1'       => '102 Ahmadu Bello Way',
                'city'        => 'Victoria Island',
                'state'       => 'Lagos',
                'postal_code' => '101241',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '18 Commercial Avenue, Yaba',
                'line1'       => '18 Commercial Avenue',
                'city'        => 'Yaba',
                'state'       => 'Lagos',
                'postal_code' => '101245',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '42 Kudirat Abiola Way, Oregun, Ikeja',
                'line1'       => '42 Kudirat Abiola Way, Oregun',
                'city'        => 'Ikeja',
                'state'       => 'Lagos',
                'postal_code' => '100212',
                'country'     => 'NIGERIA',
            ],

            // Ibadan
            [
                'address'     => '6 Osuntokun Avenue, Old Bodija',
                'line1'       => '6 Osuntokun Avenue, Old Bodija',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200285',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '12 Awolowo Road, Bodija',
                'line1'       => '12 Awolowo Road, Bodija',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200285',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '15 Magazine Road, Jericho',
                'line1'       => '15 Magazine Road, Jericho',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200263',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '88 MKO Abiola Way, Ring Road',
                'line1'       => '88 MKO Abiola Way, Ring Road',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200253',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '21 Oba Olagbegi Road, Old Bodija',
                'line1'       => '21 Oba Olagbegi Road, Old Bodija',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200285',
                'country'     => 'NIGERIA',
            ],
            [
                'address'     => '5 Oyo Road, Samonda',
                'line1'       => '5 Oyo Road, Samonda',
                'city'        => 'Ibadan',
                'state'       => 'Oyo',
                'postal_code' => '200284',
                'country'     => 'NIGERIA',
            ],
        ];
    }

    /**
     * Deterministically returns an address based on User ID or random selection.
     */
    public function getDynamicAddressForUser($userId): array
    {
        $addresses = $this->getPresetAddresses();
        $index = (int) $userId % count($addresses);

        return $addresses[$index];
    }
}
