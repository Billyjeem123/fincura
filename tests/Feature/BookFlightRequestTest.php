<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FlightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BookFlightRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user, 'sanctum');

        $this->mock(FlightService::class, function ($mock) {
            $mock->shouldReceive('bookFlight')->andReturn(['success' => true]);
        });
    }

    private function getPassenger(string $type, Carbon $dob): array
    {
        return [
            'PassengerType' => $type,
            'FirstName' => 'John',
            'LastName' => 'Doe',
            'DateOfBirth' => $dob->toDateString(),
            'PhoneNumber' => '1234567890',
            'Email' => 'john.doe@example.com',
            'Gender' => 'Male',
            'Title' => 'Mr',
        ];
    }

    private function getBookingData(array $passengers, Carbon $travelDate, ?Carbon $returningDate = null): array
    {
        $data = [
            'PassengerDetails' => $passengers,
            'BookingItemModels' => [
                [
                    'ProductType' => 'Flight',
                    'BookingData' => 'some-booking-data',
                    'BookingId' => 'some-booking-id',
                    'TargetCurrency' => 'NGN',
                ],
            ],
            'BookingId' => 'some-booking-id',
            'TravelDate' => $travelDate->toDateString(),
        ];

        if ($returningDate) {
            $data['ReturningDate'] = $returningDate->toDateString();
        }

        return $data;
    }

    public function test_valid_request_with_infant_and_child_on_travel_date()
    {
        $travelDate = Carbon::today()->addMonths(1);

        $infantDob = $travelDate->copy()->subYear(); // 1 year old on travel date
        $childDob = $travelDate->copy()->subYears(5); // 5 years old on travel date

        $passengers = [
            $this->getPassenger('infant', $infantDob),
            $this->getPassenger('child', $childDob),
        ];

        $data = $this->getBookingData($passengers, $travelDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(200);
        $response->assertJsonValidationErrors([]);
    }

    public function test_valid_request_with_infant_and_child_on_travel_and_return_dates()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $returningDate = $travelDate->copy()->addWeeks(2);

        $infantDob = $travelDate->copy()->subYear();
        $childDob = $travelDate->copy()->subYears(5);

        $passengers = [
            $this->getPassenger('infant', $infantDob),
            $this->getPassenger('child', $childDob),
        ];

        $data = $this->getBookingData($passengers, $travelDate, $returningDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(200);
        $response->assertJsonValidationErrors([]);
    }

    public function test_infant_turns_two_during_trip_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $returningDate = $travelDate->copy()->addWeeks(2);
        // Infant will be 1 on travel date, but turn 2 before returning date.
        $infantDob = $returningDate->copy()->subYears(2)->addDay();

        $passengers = [$this->getPassenger('infant', $infantDob)];
        $data = $this->getBookingData($passengers, $travelDate, $returningDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'PassengerDetails.0.DateOfBirth' => 'Infant must be under 2 years old on the returning date.'
        ]);
    }

    public function test_child_turns_twelve_during_trip_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $returningDate = $travelDate->copy()->addWeeks(2);
        // Child will be 11 on travel date, but turn 12 before returning date.
        $childDob = $returningDate->copy()->subYears(12)->addDay();

        $passengers = [$this->getPassenger('child', $childDob)];
        $data = $this->getBookingData($passengers, $travelDate, $returningDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'PassengerDetails.0.DateOfBirth' => 'Child must be under 12 years old on the returning date.'
        ]);
    }

    public function test_returning_date_before_travel_date_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $returningDate = $travelDate->copy()->subDay();

        $passengers = [$this->getPassenger('adult', Carbon::today()->subYears(30))];
        $data = $this->getBookingData($passengers, $travelDate, $returningDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'ReturningDate' => 'The returning date must be a date after or equal to travel date.'
        ]);
    }

    public function test_infant_is_over_2_on_travel_date_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $infantDob = $travelDate->copy()->subYears(2);

        $passengers = [$this->getPassenger('infant', $infantDob)];
        $data = $this->getBookingData($passengers, $travelDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'PassengerDetails.0.DateOfBirth' => 'Infant must be under 2 years old on the travel date.'
        ]);
    }

    public function test_child_is_over_12_on_travel_date_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $childDob = $travelDate->copy()->subYears(12);

        $passengers = [$this->getPassenger('child', $childDob)];
        $data = $this->getBookingData($passengers, $travelDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'PassengerDetails.0.DateOfBirth' => 'Child age must be between 2 and 11 years old on the travel date.'
        ]);
    }

    public function test_child_is_under_2_on_travel_date_is_invalid()
    {
        $travelDate = Carbon::today()->addMonths(1);
        $childDob = $travelDate->copy()->subYear();

        $passengers = [$this->getPassenger('child', $childDob)];
        $data = $this->getBookingData($passengers, $travelDate);

        $response = $this->postJson('/api/wakanow/flight/book', $data);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'PassengerDetails.0.DateOfBirth' => 'Child age must be between 2 and 11 years old on the travel date.'
        ]);
    }
}
