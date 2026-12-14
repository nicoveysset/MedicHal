<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Common\EnterpriseServiceMeshMediator;
use App\Domain\Model\Speciality;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Response;
use App\Infrastructure\Http\Router;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class AppointmentBookingRouteCharacterizationTest extends TestCase
{
    private Router $router;
    private DateTimeImmutable $slotStart;

    protected function setUp(): void
    {
        EnterpriseServiceMeshMediator::setInstance(new EnterpriseServiceMeshMediator());
        $container = Bootstrap::createContainer(':memory:');
        $this->router = $container->get(Router::class);
        $this->slotStart = new DateTimeImmutable('next monday 10:00', new DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        EnterpriseServiceMeshMediator::setInstance(null);
        parent::tearDown();
    }

    public function testBookingRoutePersistsAppointmentWithRequestedPeopleAndTime(): void
    {
        $practitionerId = $this->createPractitioner();
        $patientId = $this->createPatient();

        $bookingResponse = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitionerId, $patientId)
        ));

        self::assertSame(201, $bookingResponse->getStatusCode());
        $bookingData = $this->responseData($bookingResponse);
        self::assertTrue($bookingData['success']);
        self::assertSame($practitionerId, $bookingData['data']['practitioner_id']);
        self::assertSame($patientId, $bookingData['data']['patient_id']);
        self::assertSame($this->slotStart->format(DateTimeImmutable::ATOM), $bookingData['data']['start_time']);
        self::assertSame('CONFIRMED', $bookingData['data']['status']);

        $appointmentId = $bookingData['data']['id'];
        $getResponse = $this->router->dispatch(new Request('GET', '/api/appointments/' . $appointmentId));

        self::assertSame(200, $getResponse->getStatusCode());
        $persistedData = $this->responseData($getResponse);
        self::assertSame($appointmentId, $persistedData['data']['id']);
        self::assertSame($practitionerId, $persistedData['data']['practitioner_id']);
        self::assertSame($patientId, $persistedData['data']['patient_id']);
        self::assertSame($this->slotStart->format(DateTimeImmutable::ATOM), $persistedData['data']['start_time']);
    }

    public function testBookingRouteRejectsPractitionerOverlapWithoutCreatingAnotherAppointment(): void
    {
        $practitionerId = $this->createPractitioner();
        $firstPatient = $this->createPatient();
        $secondPatient = $this->createPatient('second.patient@example.test');

        $firstBooking = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitionerId, $firstPatient)
        ));
        self::assertSame(201, $firstBooking->getStatusCode());
        $firstAppointmentId = $this->responseData($firstBooking)['data']['id'];

        $overlappingBooking = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitionerId, $secondPatient)
        ));

        self::assertSame(409, $overlappingBooking->getStatusCode());

        $appointmentsResponse = $this->router->dispatch(new Request(
            'GET',
            '/api/practitioners/' . $practitionerId . '/appointments',
            [
                'from' => $this->slotStart->format('Y-m-d'),
                'to' => $this->slotStart->format('Y-m-d'),
            ]
        ));

        self::assertSame(200, $appointmentsResponse->getStatusCode());
        $appointments = $this->responseData($appointmentsResponse)['data'];
        self::assertCount(1, $appointments);
        self::assertSame($firstAppointmentId, $appointments[0]['id']);
    }

    private function createPractitioner(): string
    {
        $response = $this->router->dispatch(new Request('POST', '/api/practitioners', [], [
            'first_name' => 'Sophie',
            'last_name' => 'Martin',
            'email' => 'doctor@example.test',
            'phone' => '0102030405',
            'speciality' => Speciality::GENERAL_PRACTICE->value,
            'address' => '1 rue de test',
            'city' => 'Paris',
            'zip_code' => '75001',
        ]));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->responseData($response);
        self::assertTrue($data['success']);
        self::assertIsString($data['data']['id']);

        return $data['data']['id'];
    }

    private function createPatient(string $email = 'patient@example.test'): string
    {
        $response = $this->router->dispatch(new Request('POST', '/api/patients', [], [
            'first_name' => 'Jean',
            'last_name' => 'Dupont',
            'email' => $email,
            'phone' => '0607080910',
        ]));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->responseData($response);
        self::assertTrue($data['success']);
        self::assertIsString($data['data']['id']);

        return $data['data']['id'];
    }

    /**
     * @return array{practitioner_id: string, patient_id: string, start_time: string, duration_minutes: int}
     */
    private function bookingPayload(string $practitionerId, string $patientId): array
    {
        return [
            'practitioner_id' => $practitionerId,
            'patient_id' => $patientId,
            'start_time' => $this->slotStart->format(DateTimeImmutable::ATOM),
            'duration_minutes' => 30,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function responseData(Response $response): array
    {
        $json = json_encode($response->getData(), JSON_THROW_ON_ERROR);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
