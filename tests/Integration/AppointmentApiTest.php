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
    private bool $calendarUnavailable = false;
    private ?string $requestedCalendarUrl = null;

    protected function setUp(): void
    {
        EnterpriseServiceMeshMediator::setInstance(new EnterpriseServiceMeshMediator());

        $this->slotStart = new DateTimeImmutable('next monday 10:00', new DateTimeZone('UTC'));
        $this->container = Bootstrap::createContainer(':memory:');
        $this->container->instance(
            IcalCalendarService::class,
            new IcalCalendarService(function (string $url): string {
                $this->requestedCalendarUrl = $url;
                if ($this->calendarUnavailable) {
                    throw new \RuntimeException('Calendar is unavailable.');
                }

                return $this->calendarFeed;
            })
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
        self::assertSame('https://calendar.example.test/doctor.ics', $this->requestedCalendarUrl);
        self::assertCount(
            0,
            $this->container->get(AppointmentRepositoryInterface::class)->findByPractitioner($practitioner->getId())
        );
    }

    public function testBookingRouteRejectsSlotOccupiedByRecurringCalendarEvent(): void
    {
        $this->calendarFeed = $this->calendarWithWeeklyRecurrence(
            $this->slotStart->modify('-7 days')
        );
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

    public function testBookingRouteContinuesWhenCalendarCannotBeFetched(): void
    {
        $this->calendarUnavailable = true;
        $practitioner = $this->createPractitioner('https://calendar.example.test/doctor.ics');
        $patient = $this->createPatient();

        $response = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitioner->getId(), $patient->getId())
        ));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('https://calendar.example.test/doctor.ics', $this->requestedCalendarUrl);
        $appointment = $response->getData()['data'];
        self::assertInstanceOf(Appointment::class, $appointment);
        self::assertSame($practitioner->getId(), $appointment->getPractitionerId());
        self::assertSame($patient->getId(), $appointment->getPatientId());
    }

    public function testRescheduleRouteRejectsSlotOccupiedInPractitionerCalendar(): void
    {
        $this->calendarFeed = $this->calendarContainingRequestedSlot();
        $practitioner = $this->createPractitioner('https://calendar.example.test/doctor.ics');
        $patient = $this->createPatient();
        $existingStart = $this->slotStart->modify('+1 hour');

        $bookingResponse = $this->router->dispatch(new Request(
            'POST',
            '/api/appointments',
            [],
            $this->bookingPayload($practitioner->getId(), $patient->getId(), $existingStart)
        ));
        self::assertSame(201, $bookingResponse->getStatusCode());
        $appointment = $bookingResponse->getData()['data'];
        self::assertInstanceOf(Appointment::class, $appointment);

        $response = $this->router->dispatch(new Request(
            'PATCH',
            '/api/appointments/' . $appointment->getId() . '/reschedule',
            [],
            [
                'start_time' => $this->slotStart->format(DateTimeImmutable::ATOM),
                'duration_minutes' => 30,
            ]
        ));

        self::assertSame(409, $response->getStatusCode());
        $persistedAppointment = $this->container
            ->get(AppointmentRepositoryInterface::class)
            ->findById($appointment->getId());
        self::assertInstanceOf(Appointment::class, $persistedAppointment);
        self::assertSame(
            $existingStart->format(DateTimeImmutable::ATOM),
            $persistedAppointment->getSlot()->startTime->format(DateTimeImmutable::ATOM)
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
        self::assertContains(
            $this->slotStart->modify('+30 minutes')->format(DateTimeImmutable::ATOM),
            $startTimes
        );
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
    private function bookingPayload(
        string $practitionerId,
        string $patientId,
        ?DateTimeImmutable $slotStart = null
    ): array
    {
        return [
            'practitioner_id' => $practitionerId,
            'patient_id' => $patientId,
            'start_time' => ($slotStart ?? $this->slotStart)->format(DateTimeImmutable::ATOM),
            'duration_minutes' => 30,
        ];
    }

    private function calendarContainingRequestedSlot(): string
    {
        $start = $this->slotStart->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $end = $this->slotStart->modify('+30 minutes')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');

        $cancelledStart = $this->slotStart->modify('+30 minutes')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');
        $cancelledEnd = $this->slotStart->modify('+60 minutes')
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
            'BEGIN:VEVENT',
            'UID:cancelled-slot',
            'DTSTART:' . $cancelledStart,
            'DTEND:' . $cancelledEnd,
            'STATUS:CANCELLED',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }

    private function calendarWithWeeklyRecurrence(DateTimeImmutable $firstOccurrence): string
    {
        $start = $firstOccurrence->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $end = $firstOccurrence->modify('+30 minutes')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');

        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:weekly-event',
            'DTSTART:' . $start,
            'DTEND:' . $end,
            'RRULE:FREQ=WEEKLY;COUNT=4',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    }
}
