<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Application\Directory\Command\AddRoom;
use App\Application\Directory\Command\RemoveRoom;
use App\Application\Directory\Command\ReviseRoom;
use App\Application\Directory\Handler\AddRoomHandler;
use App\Application\Directory\Handler\RemoveRoomHandler;
use App\Application\Directory\Handler\ReviseRoomHandler;
use App\Domain\Directory\Entity\Room;
use App\Domain\Directory\Exception\InvalidPrice;
use App\Domain\Directory\Exception\InvalidRoomArea;
use App\Domain\Directory\Exception\InvalidRoomCapacity;
use App\Domain\Directory\Exception\InvalidRoomEquipment;
use App\Domain\Directory\Exception\InvalidRoomId;
use App\Domain\Directory\Exception\InvalidRoomName;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\RoomNameTaken;
use App\Domain\Directory\Exception\RoomNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Exception\TooManyRooms;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\RoomId;
use App\Infrastructure\Directory\Form\RoomFormType;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use App\Infrastructure\Identity\Security\SecurityUser;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A place's rooms: add, edit, remove (ADR-0037 D8). `MyPlacesController`'s rules, unchanged — read
 * its docblock; in short:
 *
 * - **The owner is `SecurityUser::id()`, the room is the route's `{roomId}`** — never the body (extra
 *   fields are ignored, AC-25).
 * - **Someone else's / unknown / malformed place or room is one 404, never 403** (the entry point
 *   would overwrite the stashed target path). `DbalPlaces::findOwned()` runs **before** the form
 *   and the handler, so Bob's invalid input on Ann's place is a 404, not a 422. The room is looked up
 *   in that same row: a GET loads no aggregate and stays one statement.
 * - **Remove checks CSRF before ownership** — one 403 for every id.
 * - **A stale save is refused by the place's `version`** (D-13 covers rooms because the list is
 *   replaced, D4): add/edit → 409 from the submitted form (the EntityManager is closed, so nothing
 *   reads through it); remove → 303 + flash.
 *
 * ponytail: no rate limiter (ADR-0036 D8 covers room writes too) — the 20-room cap bounds them.
 */
#[Route('/my-places/{id}/rooms')]
#[IsGranted('ROLE_USER')]
final class PlaceRoomsController extends AbstractController
{
    private const string ADDED = 'Room added.';
    private const string SAVED = 'Room saved.';
    private const string REMOVED = 'Room removed.';
    private const string RACED = 'This place was changed in another window. Reload the page and save again.';
    private const string RACED_REMOVE = 'This place was changed at the same moment. Check the rooms below and remove again if you still want to.';

    public function __construct(
        private readonly DbalPlaces $places,
    ) {
    }

    #[Route('/new', name: 'app_place_room_new', methods: ['GET', 'POST'])]
    public function new(string $id, Request $request, #[CurrentUser] SecurityUser $user, AddRoomHandler $add): Response
    {
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        $form = $this->createForm(RoomFormType::class, ['currency' => Currency::EUR->value]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);

            try {
                $add(new AddRoom(
                    $place['id'],
                    $user->id(),
                    $data['name'],
                    $data['area'],
                    $data['capacity'],
                    $data['rate'],
                    $data['currency'],
                    $data['equipment'],
                ));
                $this->addFlash('success', self::ADDED);

                return $this->backToRooms($place['id']);
            } catch (NotTheOwner|ServiceProviderNotFound) {
                throw $this->createNotFoundException();
            } catch (OptimisticLockException) {
                $form->addError(new FormError(self::RACED));

                return $this->page($form, $place, null, Response::HTTP_CONFLICT);
            } catch (InvalidRoomName|RoomNameTaken|InvalidRoomArea|InvalidRoomCapacity|InvalidPrice|InvalidRoomEquipment|TooManyRooms $e) {
                self::mapRefusal($form, $e);
            }
        }

        return $this->page($form, $place, null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/{roomId}/edit', name: 'app_place_room_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, string $roomId, Request $request, #[CurrentUser] SecurityUser $user, ReviseRoomHandler $revise): Response
    {
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();
        $room = self::roomIn($place['rooms'], $roomId) ?? throw $this->createNotFoundException();

        $rate = $room->hourlyRate();
        $form = $this->createForm(RoomFormType::class, [
            'name' => $room->name()->toString(),
            'area' => null === $room->area() ? '' : (string) $room->area()->toInt(),
            'capacity' => null === $room->capacity() ? '' : (string) $room->capacity()->toInt(),
            'rate' => null === $rate ? '' : $rate->toDecimalString(),
            'currency' => ($rate?->currency() ?? Currency::EUR)->value,
            'equipment' => $room->equipment()->toString(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);

            try {
                $revise(new ReviseRoom(
                    $place['id'],
                    $room->id()->toString(),
                    $user->id(),
                    $data['name'],
                    $data['area'],
                    $data['capacity'],
                    $data['rate'],
                    $data['currency'],
                    $data['equipment'],
                ));
                $this->addFlash('success', self::SAVED);

                return $this->backToRooms($place['id']);
            } catch (NotTheOwner|ServiceProviderNotFound|RoomNotFound) {
                // RoomNotFound: another tab removed it between the read above and the handler's load.
                throw $this->createNotFoundException();
            } catch (OptimisticLockException) {
                $form->addError(new FormError(self::RACED));

                return $this->page($form, $place, $room, Response::HTTP_CONFLICT);
            } catch (InvalidRoomName|RoomNameTaken|InvalidRoomArea|InvalidRoomCapacity|InvalidPrice|InvalidRoomEquipment $e) {
                self::mapRefusal($form, $e);
            }
        }

        return $this->page($form, $place, $room, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/{roomId}/remove', name: 'app_place_room_remove', methods: ['POST'])]
    public function remove(string $id, string $roomId, Request $request, #[CurrentUser] SecurityUser $user, RemoveRoomHandler $remove): Response
    {
        // The token before the lookup (ADR-0021 d.13): one 403 for every id, revealing none.
        if (!$this->isCsrfTokenValid('remove-room-'.$roomId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            // An absent room is a no-op (D-18), so a sequential double-submit is the same success.
            $remove(new RemoveRoom($place['id'], $roomId, $user->id()));
            $this->addFlash('success', self::REMOVED);
        } catch (NotTheOwner|ServiceProviderNotFound|RoomNotFound) {
            // RoomNotFound: a malformed room id only.
            throw $this->createNotFoundException();
        } catch (OptimisticLockException) {
            // D-13: another save overtook this load. Nothing was written; the list shows what won.
            $this->addFlash('error', self::RACED_REMOVE);
        }

        return $this->backToRooms($place['id']);
    }

    /**
     * The failure contract's field mapping.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private static function mapRefusal(FormInterface $form, \DomainException $e): void
    {
        if ($e instanceof TooManyRooms) {
            $form->addError(new FormError($e->getMessage()));

            return;
        }

        $field = match (true) {
            $e instanceof InvalidRoomName, $e instanceof RoomNameTaken => 'name',
            $e instanceof InvalidRoomArea => 'area',
            $e instanceof InvalidRoomCapacity => 'capacity',
            // InvalidPrice has no discriminator; its currency refusal is the one fixed message.
            $e instanceof InvalidPrice => InvalidPrice::unsupportedCurrency()->getMessage() === $e->getMessage() ? 'currency' : 'rate',
            $e instanceof InvalidRoomEquipment => 'equipment',
            default => throw $e,
        };

        $form->get($field)->addError(new FormError($e->getMessage()));
    }

    /**
     * The room of the owner's row whose id is `$roomId` — null for an unknown or malformed id.
     *
     * @param list<Room> $rooms
     */
    private static function roomIn(array $rooms, string $roomId): ?Room
    {
        try {
            $id = RoomId::fromString($roomId);
        } catch (InvalidRoomId) {
            return null;
        }

        foreach ($rooms as $room) {
            if ($room->id()->equals($id)) {
                return $room;
            }
        }

        return null;
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     *
     * @return array{name: string, area: string, capacity: string, rate: string, currency: string, equipment: string}
     */
    private static function submitted(FormInterface $form): array
    {
        /** @var array{name: string, area: string, capacity: string, rate: string, currency: ?string, equipment: string} $data */
        $data = $form->getData();

        // An empty select is null; the handler ignores it with a blank amount, refuses it otherwise.
        return ['currency' => $data['currency'] ?? ''] + $data;
    }

    private function backToRooms(string $placeId): RedirectResponse
    {
        return $this->redirectToRoute('app_place_edit', ['id' => $placeId, '_fragment' => 'rooms'], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     * @param array{id: string, name: string}     $place
     */
    private function page(FormInterface $form, array $place, ?Room $room, int $status): Response
    {
        return $this->render('directory/room_form.html.twig', [
            'form' => $form->createView(),
            'place' => $place,
            'room' => $room,
        ], new Response(null, $status));
    }
}
