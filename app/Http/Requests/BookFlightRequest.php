<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class BookFlightRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'PassengerDetails' => ['required', 'array', 'min:1'],
            'PassengerDetails.*.PassengerType' => ['required', 'string'],
            'PassengerDetails.*.FirstName' => ['required', 'string'],
            'PassengerDetails.*.MiddleName' => ['nullable', 'string'],
            'PassengerDetails.*.LastName' => ['required', 'string'],
            'PassengerDetails.*.DateOfBirth' => ['required', 'date'],
            'PassengerDetails.*.PhoneNumber' => ['required', 'string'],
            'PassengerDetails.*.PassportNumber' => ['nullable', 'string'],
            'PassengerDetails.*.ExpiryDate' => ['nullable', 'date'],
            'PassengerDetails.*.PassportIssuingAuthority' => ['nullable', 'string'],
            'PassengerDetails.*.Email' => ['required', 'email'],
            'PassengerDetails.*.Gender' => ['required', 'string'],
            'PassengerDetails.*.Title' => ['required', 'string'],
            'PassengerDetails.*.City' => ['nullable', 'string'],
            'PassengerDetails.*.Country' => ['nullable', 'string'],
            'PassengerDetails.*.CountryCode' => ['nullable', 'string'],
            'PassengerDetails.*.PostalCode' => ['nullable', 'string'],

            'BookingItemModels' => ['required', 'array', 'min:1'],
            'BookingItemModels.*.ProductType' => ['required', 'string'],
            'BookingItemModels.*.BookingData' => ['required', 'string'],
            'BookingItemModels.*.BookingId' => ['required', 'string'],
            'BookingItemModels.*.TargetCurrency' => ['required', 'string'],

            'BookingId' => ['required', 'string'],

            'TravelDate' => ['required', 'date'],
            'ReturningDate' => ['nullable', 'date', 'after_or_equal:TravelDate'],
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {

            $passengers = $this->input('PassengerDetails', []);
            $travelDate = Carbon::parse($this->input('TravelDate'));
            $returningDate = $this->input('ReturningDate') ? Carbon::parse($this->input('ReturningDate')) : null;

            /**
             * 1. Total passenger count must not exceed 9
             */
            if (count($passengers) > 9) {
                $validator->errors()->add(
                    'PassengerDetails',
                    'Total number of passengers must not exceed 9.'
                );
            }

            /**
             * 2. Validate passenger ages
             */
            foreach ($passengers as $i => $passenger) {

                if (!isset($passenger['DateOfBirth'], $passenger['PassengerType'])) {
                    continue;
                }

                $dob = Carbon::parse($passenger['DateOfBirth']);

                $ageOnTravel = $dob->diffInYears($travelDate);

                $type = strtolower($passenger['PassengerType']);

                switch ($type) {
                    case 'adult':
                        if ($ageOnTravel < 12) {
                            $validator->errors()->add(
                                "PassengerDetails.$i.DateOfBirth",
                                "Adult must be at least 12 years old on the travel date."
                            );
                        }
                        break;

                    case 'child':
                        if ($ageOnTravel < 2 || $ageOnTravel >= 12) {
                            $validator->errors()->add(
                                "PassengerDetails.$i.DateOfBirth",
                                "Child age must be between 2 and 11 years old on the travel date."
                            );
                        }

                        if ($returningDate) {
                            $ageOnReturning = $dob->diffInYears($returningDate);
                            if ($ageOnReturning >= 12) {
                                $validator->errors()->add(
                                    "PassengerDetails.$i.DateOfBirth",
                                    "Child must be under 12 years old on the returning date."
                                );
                            }
                        }
                        break;

                    case 'infant':
                        if ($ageOnTravel >= 2) {
                            $validator->errors()->add(
                                "PassengerDetails.$i.DateOfBirth",
                                "Infant must be under 2 years old on the travel date."
                            );
                        }

                        if ($returningDate) {
                            $ageOnReturning = $dob->diffInYears($returningDate);
                            if ($ageOnReturning >= 2) {
                                $validator->errors()->add(
                                    "PassengerDetails.$i.DateOfBirth",
                                    "Infant must be under 2 years old on the returning date."
                                );
                            }
                        }
                        break;

                    default:
                        $validator->errors()->add(
                            "PassengerDetails.$i.PassengerType",
                            "PassengerType must be Adult, Child, or Infant."
                        );
                }
            }
        });
    }
}
