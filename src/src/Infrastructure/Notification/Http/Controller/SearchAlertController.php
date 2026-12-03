<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Http\Controller;

use App\Application\Notification\Handler\ListSearchAlertsHandler;
use App\Application\Notification\Query\ListSearchAlerts;
use App\Domain\Notification\Entity\SearchAlert;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalAttributeSchema;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalCategoryOutline;
use App\Infrastructure\Identity\Security\SecurityUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Your search alerts" (ADR-0033): the list, subscribe and cancel. `#[IsGranted]` is belt and braces
 * with the anchored `^/alerts(/|$)` line in `security.yaml` (ADR-0015).
 *
 * THE RULES THIS CLASS KEEPS:
 * - **The subscriber is always `SecurityUser::id()`**, never anything from the request (N-1).
 * - **No route `requirements`** (a route-level 404 would differ from the controller's) and **no GET
 *   writes** (ADR-0015).
 * - **Paused is the handler's `dropped`, never decided here** (N-8): this class only words it.
 *   Notification never reads `archived_at` or a Catalog table itself — labels come from Catalog's
 *   read model, a UI crossing (ADR-0019), **once per page**: the category outline, the attribute
 *   labels, the option labels (plan D9, AC-19's 1 + 2N + 3). A label with no row is worded
 *   "a filter that no longer exists", never an error.
 * - **Nothing here logs.**
 */
#[IsGranted('ROLE_USER')]
final class SearchAlertController extends AbstractController
{
    private const string GONE = 'a filter that no longer exists';

    public function __construct(
        private readonly ListSearchAlertsHandler $listAlerts,
        private readonly DbalCategoryOutline $outline,
        private readonly DbalAttributeSchema $schema,
    ) {
    }

    #[Route('/alerts', name: 'app_alerts', methods: ['GET'])]
    public function list(#[CurrentUser] SecurityUser $user): Response
    {
        return $this->listPage($user, Response::HTTP_OK);
    }

    /**
     * The list page, with an optional root error (a refused subscribe or cancel re-renders it).
     */
    private function listPage(SecurityUser $user, int $status, ?string $error = null): Response
    {
        $rows = ($this->listAlerts)(new ListSearchAlerts($user->id()));

        return $this->render('notification/alerts.html.twig', [
            'alerts' => [] === $rows ? [] : $this->describe($rows),
            'error' => $error,
        ], new Response(null, $status));
    }

    /**
     * One view row per alert. Every label is read once for the whole page (plan D9).
     *
     * @param list<array{alert: SearchAlert, dropped: list<array{kind: 'category'|'attribute'|'option'|'price'|'text', id: ?string}>}> $rows
     *
     * @return list<array{id: string, description: string, query: array<string, mixed>, createdAt: \DateTimeImmutable, paused: ?string}>
     */
    private function describe(array $rows): array
    {
        $attributeIds = [];
        $optionIds = [];
        foreach ($rows as $row) {
            $query = $row['alert']->criteria()->toQuery();
            foreach ($query['f'] ?? [] as $attribute => $values) {
                $attributeIds[$attribute] = true;
                foreach ($values as $value) {
                    if ('yes' !== $value && 'no' !== $value) {
                        $optionIds[$value] = true;
                    }
                }
            }
            foreach (array_keys($query['r'] ?? []) as $attribute) {
                $attributeIds[$attribute] = true;
            }
        }

        $categories = [];
        foreach ($this->outline->rows() as $category) {
            $categories[$category['id']] = $category['name'];
        }
        $attributes = $this->schema->attributeLabels(array_map('strval', array_keys($attributeIds)));
        $options = $this->schema->optionLabels(array_map('strval', array_keys($optionIds)));

        $view = [];
        foreach ($rows as $row) {
            $query = $row['alert']->criteria()->toQuery();
            $view[] = [
                'id' => $row['alert']->id()->toString(),
                'description' => self::description($query, $categories, $attributes, $options),
                'query' => $query,
                'createdAt' => $row['alert']->createdAt(),
                'paused' => self::pausedReason($row['dropped'], $attributes, $options),
            ];
        }

        return $view;
    }

    /**
     * "Basses · Brand: Fender · Strings: 5–6 strings · Price: up to 800 EUR · “jazz”" — category,
     * then each attribute in canonical (id) order, price, text.
     *
     * @param array{category?: string, f?: array<string, list<string>>, r?: array<string, array{min?: string, max?: string}>, price?: array{currency: string, min?: string, max?: string}, q?: string} $query
     * @param array<string, string>                                                                                                                                                                    $categories
     * @param array<string, array{label: string, unit: ?string}>                                                                                                                                       $attributes
     * @param array<string, string>                                                                                                                                                                    $options
     */
    private static function description(array $query, array $categories, array $attributes, array $options): string
    {
        $parts = [];

        if (isset($query['category'])) {
            $parts[] = $categories[$query['category']] ?? 'A category that no longer exists';
        }

        $filters = [];
        foreach ($query['f'] ?? [] as $attribute => $values) {
            $filters[$attribute] = ($attributes[$attribute]['label'] ?? self::GONE).': '.implode(', ', array_map(
                static fn (string $value): string => match ($value) {
                    'yes' => 'Yes',
                    'no' => 'No',
                    default => $options[$value] ?? self::GONE,
                },
                $values,
            ));
        }
        foreach ($query['r'] ?? [] as $attribute => $bounds) {
            $unit = $attributes[$attribute]['unit'] ?? null;
            $filters[$attribute] = ($attributes[$attribute]['label'] ?? self::GONE).': '.self::bounds($bounds, null === $unit ? '' : ' '.$unit);
        }
        ksort($filters, \SORT_STRING);
        array_push($parts, ...array_values($filters));

        if (isset($query['price'])) {
            $price = $query['price'];
            $parts[] = 'Price: '.(isset($price['min']) || isset($price['max'])
                ? self::bounds($price, ' '.$price['currency'])
                : 'in '.$price['currency']);
        }

        if (isset($query['q'])) {
            $parts[] = '“'.$query['q'].'”';
        }

        return implode(' · ', $parts);
    }

    /**
     * @param array{min?: string, max?: string} $bounds at least one
     */
    private static function bounds(array $bounds, string $suffix): string
    {
        return match (true) {
            isset($bounds['min'], $bounds['max']) => $bounds['min'].'–'.$bounds['max'].$suffix,
            isset($bounds['min']) => 'from '.$bounds['min'].$suffix,
            default => 'up to '.($bounds['max'] ?? '').$suffix,
        };
    }

    /**
     * The Paused marker's one line, from the handler's `dropped` (N-8) — null when in force. A
     * dropped category is the only reason shown (`droppedFrom()` reports it alone).
     *
     * @param list<array{kind: 'category'|'attribute'|'option'|'price'|'text', id: ?string}> $dropped
     * @param array<string, array{label: string, unit: ?string}>                             $attributes
     * @param array<string, string>                                                          $options
     */
    private static function pausedReason(array $dropped, array $attributes, array $options): ?string
    {
        if ([] === $dropped) {
            return null;
        }

        $named = static fn (?string $label): string => null === $label ? self::GONE : '‘'.$label.'’';

        $reasons = array_map(static fn (array $drop): string => match ($drop['kind']) {
            'category' => 'this category no longer exists',
            'attribute' => $named($attributes[(string) $drop['id']]['label'] ?? null).' is no longer a filter here',
            'option' => $named($options[(string) $drop['id']] ?? null).' is no longer offered',
            'price' => 'prices in '.$drop['id'].' are no longer searchable',
            'text' => 'your search text can no longer be used',
        }, $dropped);

        return 'Paused — '.implode('; ', $reasons);
    }
}
