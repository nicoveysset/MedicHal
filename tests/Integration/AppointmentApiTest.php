<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Common\EnterpriseServiceMeshMediator;
use App\Application\Service\IcalCalendarService;
use App\Domain\Model\Appointment;
use App\Domain\Model\Patient;
use App\Domain\Model\Practitioner;
use App\Domain\Model\Speciality;
use App\Domain\Repository\AppointmentRepositoryInterface;
use App\Domain\Repository\PatientRepositoryInterface;
use App\Domain\Repository\PractitionerRepositoryInterface;
use App\Infrastructure\Bootstrap;
use App\Infrastructure\Container\Container;
use App\Infrastructure\Http\Request;
use App\Infrastructure\Http\Router;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class AppointmentApiTest extends TestCase
{
    private Container $container;
    private Router $router;
    private DateTimeImmutable $slotStart;
    private string $calendarFeed = '';

    protected function setUp(): void
    {
        EnterpriseServiceMeshMediator::setInstance(new EnterpriseServiceMeshMediator());

        $this->slotStart = new DateTimeImmutable('next monday 10:00', new DateTimeZone('UTC'));
        $this->container = Bootstrap::createContainer(':memory:');
        $this->container->instance(
            IcalCalendarService::class,
            new IcalCalendarService(fn(string $url): string => $this->calendarFeed)
        );
        $this->router = $this->container->get(Router::class);
    }

    protected function tearDown(): void
    {
        EnterpriseServiceMeshMediator::setInstance(null);
        parent::tearDown();
    }

    public function testBookingRouteRejectsSlotOccupiedInPractitionerCalendar(): void
    {
        $this->calendarFeed = $this->calendarContainingRequestedSlot();
        $practitioner = $this->createPractitioner('https://calendar.example.test/doctor.ics');
        $patient = $this->createPatient();

        $response = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitioner->getId(), $patient->getId())
        ));

        self::assertSame(409, $response->getStatusCode());
        self::assertCount(
            0,
            $this->container->get(AppointmentRepositoryInterface::class)->findByPractitioner($practitioner->getId())
        );
    }

    public function testAvailableSlotsRouteOmitsTimesBusyInPractitionerCalendar(): void
    {
        $this->calendarFeed = $this->calendarContainingRequestedSlot();
        $practitioner = $this->createPractitioner('https://calendar.example.test/doctor.ics');

        $response = $this->router->dispatch(new Request(
            'GET',
            '/api/practitioners/' . $practitioner->getId() . '/slots',
            ['date' => $this->slotStart->format('Y-m-d')]
        ));

        self::assertSame(200, $response->getStatusCode());
        $responseData = $response->getData();
        $slots = $responseData['data']['slots'][$this->slotStart->format('Y-m-d')];
        $startTimes = array_column($slots, 'start_time');

        self::assertNotContains($this->slotStart->format(DateTimeImmutable::ATOM), $startTimes);
    }

    public function testBookingRouteCreatesAppointmentForDistinctPractitionerAndPatientIds(): void
    {
        $practitioner = $this->createPractitioner();
        $patient = $this->createPatient();

        self::assertNotSame($practitioner->getId(), $patient->getId());

        $response = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitioner->getId(), $patient->getId())
        ));

        self::assertSame(201, $response->getStatusCode());
        $appointmentData = $response->getData()['data'];
        self::assertInstanceOf(Appointment::class, $appointmentData);
        self::assertSame($practitioner->getId(), $appointmentData->getPractitionerId());
        self::assertSame($patient->getId(), $appointmentData->getPatientId());
    }

    public function testPractitionerUpdateRouteCanConfigureCalendarUrl(): void
    {
        $practitioner = $this->createPractitioner();
        $calendarUrl = 'https://calendar.example.test/updated.ics';

        $response = $this->router->dispatch(new Request(
            'PUT',
            '/api/practitioners/' . $practitioner->getId(),
            [],
            ['ical_url' => $calendarUrl]
        ));

        self::assertSame(200, $response->getStatusCode());
        $updatedPractitioner = $this->container
            ->get(PractitionerRepositoryInterface::class)
            ->findById($practitioner->getId());
        self::assertInstanceOf(Practitioner::class, $updatedPractitioner);
        self::assertSame($calendarUrl, $updatedPractitioner->getIcalUrl());
    }

    private function createPractitioner(?string $calendarUrl = null): Practitioner
    {
        $body = [
            'first_name' => 'Sophie',
            'last_name' => 'Martin',
            'email' => 'doctor@example.test',
            'phone' => '0102030405',
            'speciality' => Speciality::GENERAL_PRACTICE->value,
            'address' => '1 rue de test',
            'city' => 'Paris',
            'zip_code' => '75001',
            'ical_url' => $calendarUrl,
        ];
        $response = $this->router->dispatch(new Request('POST', '/api/practitioners', [], $body));

        self::assertSame(201, $response->getStatusCode());
        $responsePractitioner = $response->getData()['data'];
        self::assertInstanceOf(Practitioner::class, $responsePractitioner);
        self::assertStringNotContainsString('ical_url', json_encode($responsePractitioner, JSON_THROW_ON_ERROR));

        $practitioner = $this->container
            ->get(PractitionerRepositoryInterface::class)
            ->findById($responsePractitioner->getId());
        self::assertInstanceOf(Practitioner::class, $practitioner);
        self::assertSame($calendarUrl, $practitioner->getIcalUrl());

        return $practitioner;
    }

    private function createPatient(): Patient
    {
        $response = $this->router->dispatch(new Request('POST', '/api/patients', [], [
            'first_name' => 'Jean',
            'last_name' => 'Dupont',
            'email' => 'patient@example.test',
            'phone' => '0607080910',
        ]));

        self::assertSame(201, $response->getStatusCode());
        $patient = $response->getData()['data'];
        self::assertInstanceOf(Patient::class, $patient);

        return $patient;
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

    private function calendarContainingRequestedSlot(): string
    {
        $start = $this->slotStart->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $end = $this->slotStart->modify('+30 minutes')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');

        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:busy-slot',
            'DTSTART:' . $start,
            'DTEND:' . $end,
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }
}
