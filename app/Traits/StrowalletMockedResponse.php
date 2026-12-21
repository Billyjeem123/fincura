<?php

namespace App\Traits;

use Illuminate\Support\Str;

trait StrowalletMockedResponse
{
    /**
     * Get a mocked successful (pending) KYC initiation response.
     */

    public function mockStrowalletKycPendingResponse(): array
    {
        return [
                'success' => true,
                 'data' => [
                    'success' => true,
                    'message' => 'Card KYC initiated successfully',
                    'data' => [
                        'reference'       => 'ZIIR_KYC_XSLKX7FM5L3Z9FAA',
                        'kyc_id'          => 125,
                        'customer_id'     => 'c05a4d3d-91c9-4148-95d9-fda345c124d2',
                        'email'           => 'billyhadiattaofeeq@gmail.com',
                        'status'          => 'pending',
                        'completion_link' => '',
                    ],
                ],
                'status_code' => 200,
        ];
    }



    /**
     * Get a mocked provider-level rejection response (wrapped as returned by makeApiCall).
     */
    public function mockStrowalletKycRejectedResponse(array $overrides = []): array
    {
        return [
            'success' => true,
            'data' => [
                'success' => true,
                'message' => 'Card KYC initiated successfully',
                'data' => array_merge([
                    'reference'       => 'ZIIR_KYC_KI95ILDSDDP1WKPG',
                    'kyc_id'          => 125,
                    'customer_id'     => 'c05a4d3d-91c9-4148-95d9-fda345c124d2',
                    'email'           => 'billyhadiattaofeeq@gmail.com',
                    'status'          => 'rejected',
                    'completion_link' => '',
                ], $overrides),
            ],
            'status_code' => 200,
        ];
    }



    /**
     * Get a mocked approved KYC response.
     */
    public function mockStrowalletKycApprovedResponse(array $overrides = []): array
    {
        return [
            'success' => true,
            'data' => [
                'success' => true,
                'message' => 'Card KYC approved successfully',
                'data' => array_merge([
                    'reference'       => 'ZIIR_KYC_' . strtoupper(bin2hex(random_bytes(8))),
                    'kyc_id'          => rand(100, 999),
                    'customer_id'     => 'c05a4d3d-91c9-4148-95d9-fda345c124d2',
                    'email'           => 'user@example.com',
                    'status'          => 'approved',
                    'completion_link' => '',
                ], $overrides),
            ],
            'status_code' => 200,
        ];
    }




    /**
     * Get a mocked 422 Unprocessable Entity / Validation Error response.
     */
    public function mockStrowalletValidationErrorResponse(array $errors = []): array
    {
        return [
            'success' => false,
            'message' => 'Validation failed.',
            'errors'  => array_merge([
                'id_front_image' => ['The id front image field is required.'],
                'state'          => ['The state field is required.'],
            ], $errors),
            'status_code' => 422,
        ];
    }

    /**
     * Get a mocked 500 / Provider unreachable error response.
     */
    public function mockStrowalletApiErrorResponse(string $message = 'Unable to reach provider, please try again later'): array
    {
        return [
            'success'     => false,
            'message'     => $message,
            'status_code' => 500,
        ];
    }


    private function mockCardCreationResponse(): array
    {
        return [
            'success' => true,
            'message' => 'Card creation in progress',
            'response' => [
                'name_on_card' => 'John Doe',
                'card_id' => '1cebaa-b985-00457b3f9a8a',
                'card_created_date' => '2026-04-25',
                'card_type' => 'virtual',
                'card_brand' => 'visa',
                'card_user_id' => '6ec57-81c4-1727dbf219e5',
                'reference' => 'CARD_CREATE_22A',
                'card_status' => 'processing',
                'customer_id' => 'c5a9bc-9ba9-b1fff03a7675',
            ],
        ];
    }



    /**
     * Mock response generator for NGN Card funding testing.
     *
     * @param string $cardId
     * @param float $amountUSD
     * @return array
     */
    private function getMockedCardFundingResponse(string $cardId = "01a1353c-02a3-7f13-a8f3-132e7c15802d", float $amountUSD = 4.0): array
    {
        $reference = 'ZiiroCard_Fund_' . strtoupper(Str::random(7));
        $ref = "Ziirocard_fund_JDP5ZAD";

        return [
            'success' => true,
            'data' => [
                'success' => true,
                'message' => 'Card funding request submitted successfully.',
                'response' => [
                    'card_id' => $cardId,
                    'amount' => $amountUSD,
                    'type' => 'fund',
                    'reference' => $ref,
                    'status' => 'pending',
                ],
            ],
            'status_code' => 200,
        ];
    }


    /**
     * Mock response structure for card withdrawal requests.
     *
     * @return array
     */
    private function mockWithdrawalResponse(): array
    {
        return [
            'success' => true,
            'data' => [
                'success' => true,
                'message' => 'Card withdrawal request submitted successfully.',
                'response' => [
                    'card_id'   => '01a1353c-02a3-7f13-a8f3-132e7c15802d',
                    'amount'    => 1,
                    'type'      => 'withdraw',
                    'reference' => 'Ziirowithdraw_3WHMYLH',
                    'status'    => 'pending',
                ],
            ],
            'status_code' => 200,
        ];
    }
}
