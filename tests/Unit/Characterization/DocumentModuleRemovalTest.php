<?php

declare(strict_types=1);

namespace Tests\Unit\Characterization;

use App\Application\Common\EnterpriseServiceMeshMediator;
use App\Application\DTO\CreatePatientDTO;
use App\Application\Service\PatientService;
use App\Domain\Model\Patient;
use App\Domain\Repository\PatientRepositoryInterface;
use PHPUnit\Framework\TestCase;

class DocumentModuleRemovalTest extends TestCase
{
    protected function tearDown(): void
    {
        EnterpriseServiceMeshMediator::setInstance(null);
        parent::tearDown();
    }

    public function testPatientCreationStillCompletesItsServiceCascade(): void
    {
        $mediator = new EnterpriseServiceMeshMediator();
        EnterpriseServiceMeshMediator::setInstance($mediator);

        $repository = $this->createMock(PatientRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findByEmail')
            ->with('patient@example.test')
            ->willReturn(null);

        $savedPatient = null;
        $repository->expects(self::once())
            ->method('save')
            ->willReturnCallback(static function (Patient $patient) use (&$savedPatient): void {
                $savedPatient = $patient;
            });

        $service = new PatientService($repository, $mediator);
        $patient = $service->createPatient(
            new CreatePatientDTO('Alex', 'Martin', 'patient@example.test', '0102030405')
        );

        self::assertSame($patient, $savedPatient);
        self::assertSame(Patient::class, $mediator->getSharedState('last_bound_entity_class'));
        self::assertSame($patient->getId(), $mediator->getSharedState('last_bound_entity_id'));
    }

    public function testPatientDeletionStillCompletesItsServiceCascade(): void
    {
        $mediator = new EnterpriseServiceMeshMediator();
        EnterpriseServiceMeshMediator::setInstance($mediator);

        $patient = new Patient(
            'patient-to-delete',
            'Alex',
            'Martin',
            'patient@example.test',
            '0102030405'
        );
        $repository = $this->createMock(PatientRepositoryInterface::class);
        $repository->expects(self::once())
            ->method('findById')
            ->with($patient->getId())
            ->willReturn($patient);
        $repository->expects(self::once())
            ->method('delete')
            ->with($patient->getId());

        $service = new PatientService($repository, $mediator);
        $service->deletePatient($patient->getId());

        self::assertSame(
            'DELETE_PATIENT',
            $mediator->getSharedState('last_cascade')['operation'] ?? null
        );
        self::assertSame(Patient::class, $mediator->getSharedState('last_bound_entity_class'));
        self::assertSame([PatientService::class], array_keys($mediator->getAllRegisteredServices()));
    }
}
