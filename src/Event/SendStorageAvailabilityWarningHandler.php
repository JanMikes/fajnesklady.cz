<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Contract;
use App\Enum\UserRole;
use App\Repository\OrderRepository;
use App\Repository\UserRepository;
use App\Service\AtRiskContractChecker;
use App\Service\OrderStatusUrlGenerator;
use App\Service\Place\PlaceAddressFormatter;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendStorageAvailabilityWarningHandler
{
    public function __construct(
        private OrderRepository $orderRepository,
        private UserRepository $userRepository,
        private AtRiskContractChecker $atRiskContractChecker,
        private MailerInterface $mailer,
        private OrderStatusUrlGenerator $statusUrlGenerator,
        private PlaceAddressFormatter $addressFormatter,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(OrderCreated $event): void
    {
        $order = $this->orderRepository->get($event->orderId);
        $storage = $order->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();
        $now = $this->clock->now();

        $atRiskContracts = $this->atRiskContractChecker->findAtRiskContracts($storageType, $now);

        if (0 === count($atRiskContracts)) {
            return;
        }

        $notifiedUsers = [];

        foreach ($atRiskContracts as $contract) {
            $this->sendUserWarningEmail($contract);
            $notifiedUsers[] = [
                'userName' => $contract->user->fullName,
                'userEmail' => $contract->user->email,
                'storageNumber' => $contract->storage->number,
                'contractEndDate' => $contract->endDate->format('d.m.Y'),
            ];
        }

        $this->sendAdminSummaryEmail($storageType, $place, $notifiedUsers);
    }

    private function sendUserWarningEmail(Contract $contract): void
    {
        $user = $contract->user;
        $storage = $contract->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();

        // Signed link straight to this contract's prolongation page (spec 077),
        // same as the expiration reminder — the e-mail asks the tenant to
        // extend, so it must not dump them on the generic portal dashboard.
        $prolongUrl = $this->statusUrlGenerator->generateProlongation($contract);

        $email = (new TemplatedEmail())
            ->from(new Address('noreply@fajnesklady.cz', 'Fajnesklady.cz'))
            ->to(new Address($user->email, $user->fullName))
            ->subject(sprintf('Upozornění - Váš typ skladu je žádaný - %s', $place->name))
            ->htmlTemplate('email/storage_availability_warning.html.twig')
            ->context([
                'name' => $user->fullName,
                'placeName' => $place->name,
                'placeAddress' => $this->addressFormatter->format($place),
                'placeNavigationUrl' => $this->addressFormatter->navigationUrl($place),
                'storageTypeName' => $storageType->name,
                'storageNumber' => $storage->number,
                'endDate' => $contract->endDate->format('d.m.Y'),
                'prolongUrl' => $prolongUrl,
            ]);
        $email->getHeaders()->addTextHeader('X-Order-Id', $contract->order->id->toRfc4122());

        $this->mailer->send($email);
    }

    /**
     * @param array<array{userName: string, userEmail: string, storageNumber: string, contractEndDate: string|null}> $notifiedUsers
     */
    private function sendAdminSummaryEmail(\App\Entity\StorageType $storageType, \App\Entity\Place $place, array $notifiedUsers): void
    {
        $admins = $this->userRepository->findByRole(UserRole::ADMIN);

        if (0 === count($admins)) {
            return;
        }

        $notificationCount = count($notifiedUsers);

        foreach ($admins as $admin) {
            $email = (new TemplatedEmail())
                ->from(new Address('noreply@fajnesklady.cz', 'Fajnesklady.cz'))
                ->to(new Address($admin->email, $admin->fullName))
                ->subject(sprintf('Oznámení o dostupnosti skladů - %d uživatelů upozorněno', $notificationCount))
                ->htmlTemplate('email/storage_availability_warning_admin.html.twig')
                ->context([
                    'adminName' => $admin->fullName,
                    'placeName' => $place->name,
                    'placeAddress' => $this->addressFormatter->format($place),
                    'placeNavigationUrl' => $this->addressFormatter->navigationUrl($place),
                    'storageTypeName' => $storageType->name,
                    'notifiedUsers' => $notifiedUsers,
                    'notificationCount' => $notificationCount,
                ]);

            $this->mailer->send($email);
        }
    }
}
