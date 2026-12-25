<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Http;

use App\Application\Editorial\Command\AddGearBrand;
use App\Application\Editorial\Command\AddGearModel;
use App\Application\Editorial\Command\DeleteGearBrand;
use App\Application\Editorial\Command\DeleteGearModel;
use App\Application\Editorial\Command\RenameGearBrand;
use App\Application\Editorial\Command\RenameGearModel;
use App\Application\Editorial\Handler\AddGearBrandHandler;
use App\Application\Editorial\Handler\AddGearModelHandler;
use App\Application\Editorial\Handler\DeleteGearBrandHandler;
use App\Application\Editorial\Handler\DeleteGearModelHandler;
use App\Application\Editorial\Handler\RenameGearBrandHandler;
use App\Application\Editorial\Handler\RenameGearModelHandler;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Exception\GearNotDeletable;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\ValueObject\MatchKey;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalAttributeSchema;
use App\Infrastructure\Editorial\Persistence\Doctrine\DbalGear;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The gear list's admin pages (ADR-0045). Role on the class **and** in `access_control` (ADR-0005).
 * Every action is a small POST form that answers 303 with a flash, so the next page always reads
 * with a fresh EntityManager (a unique violation closes it).
 */
#[Route('/admin/gear', requirements: ['id' => Requirement::UUID, 'modelId' => Requirement::UUID])]
#[IsGranted('ROLE_ADMIN')]
final class GearAdminController extends AbstractController
{
    /** One token for every form of the gear pages. */
    private const string TOKEN = 'gear';

    public function __construct(
        private readonly DbalGear $gear,
    ) {
    }

    #[Route('', name: 'admin_gear_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('editorial/admin/gear/index.html.twig', ['brands' => $this->gear->brands()]);
    }

    /** Active Brand options, those sellers can pick, whose name is in no gear brand: no suggestions, no articles. */
    #[Route('/unmatched', name: 'admin_gear_unmatched', methods: ['GET'])]
    public function unmatched(DbalAttributeSchema $schema): Response
    {
        $attributes = $schema->gearAttributes();
        $keys = $this->gear->brandKeys();

        return $this->render('editorial/admin/gear/unmatched.html.twig', [
            'roots' => $attributes['roots'],
            'options' => array_values(array_filter(
                $attributes['brandOptions'],
                static fn (array $option): bool => !$option['archived'] && !isset($keys[MatchKey::of($option['label'])?->toString() ?? '']),
            )),
        ]);
    }

    #[Route('/{id}', name: 'admin_gear_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        return $this->render('editorial/admin/gear/show.html.twig', [
            'brand' => $this->gear->brand($id) ?? throw $this->createNotFoundException(),
            'models' => $this->gear->models($id),
        ]);
    }

    #[Route('', name: 'admin_gear_add', methods: ['POST'])]
    public function add(Request $request, AddGearBrandHandler $add): Response
    {
        $id = null;
        $this->act($request, static function (string $name) use ($add, &$id): void {
            $id = $add(new AddGearBrand($name));
        }, 'Brand added.');

        return null === $id ? $this->toIndex() : $this->toBrand($id);
    }

    #[Route('/{id}/rename', name: 'admin_gear_rename', methods: ['POST'])]
    public function rename(string $id, Request $request, RenameGearBrandHandler $rename): Response
    {
        $this->act($request, static fn (string $name) => $rename(new RenameGearBrand($id, $name)), 'Brand renamed.');

        return $this->toBrand($id);
    }

    #[Route('/{id}/delete', name: 'admin_gear_delete', methods: ['POST'])]
    public function delete(string $id, Request $request, DeleteGearBrandHandler $delete): Response
    {
        return $this->act($request, static fn () => $delete(new DeleteGearBrand($id)), 'Brand deleted.')
            ? $this->toIndex()
            : $this->toBrand($id);
    }

    #[Route('/{id}/models', name: 'admin_gear_model_add', methods: ['POST'])]
    public function addModel(string $id, Request $request, AddGearModelHandler $add): Response
    {
        $this->act($request, static fn (string $name) => $add(new AddGearModel($id, $name)), 'Model added.');

        return $this->toBrand($id);
    }

    #[Route('/{id}/models/{modelId}/rename', name: 'admin_gear_model_rename', methods: ['POST'])]
    public function renameModel(string $id, string $modelId, Request $request, RenameGearModelHandler $rename): Response
    {
        $this->act($request, static fn (string $name) => $rename(new RenameGearModel($id, $modelId, $name)), 'Model renamed.');

        return $this->toBrand($id);
    }

    #[Route('/{id}/models/{modelId}/delete', name: 'admin_gear_model_delete', methods: ['POST'])]
    public function deleteModel(string $id, string $modelId, Request $request, DeleteGearModelHandler $delete): Response
    {
        $this->act($request, static fn () => $delete(new DeleteGearModel($id, $modelId)), 'Model deleted.');

        return $this->toBrand($id);
    }

    /**
     * Token first (one 403 for every id), then the command with the submitted name, then a flash.
     *
     * @param \Closure(string): mixed $command
     */
    private function act(Request $request, \Closure $command, string $success): bool
    {
        // The raw body, never `InputBag`'s typed getters: `name[]=x` is a bad name here, not a 400.
        $body = $request->request->all();
        $token = $body['_token'] ?? null;
        if (!\is_string($token) || !$this->isCsrfTokenValid(self::TOKEN, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = $body['name'] ?? '';
        try {
            $command(\is_string($name) ? $name : '');
        } catch (GearNotFound) {
            throw $this->createNotFoundException();
        } catch (InvalidGearName|GearNameTaken|GearNotDeletable $e) {
            $this->addFlash('error', $e->getMessage());

            return false;
        }

        $this->addFlash('success', $success);

        return true;
    }

    private function toIndex(): Response
    {
        return $this->redirectToRoute('admin_gear_index', [], Response::HTTP_SEE_OTHER);
    }

    private function toBrand(string $id): Response
    {
        return $this->redirectToRoute('admin_gear_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }
}
