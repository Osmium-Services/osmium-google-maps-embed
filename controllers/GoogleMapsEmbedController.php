<?php

declare(strict_types=1);

namespace Osmium\Services\GoogleMapsEmbed\Controllers;

use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Services\GoogleMapsEmbed\Models\GoogleMapsEmbed;
use Osmium\Services\GoogleMapsEmbed\Models\GoogleMapsEmbedText;

/**
 * Google Maps Embed admin - the maps, the editor for one map, and the AJAX actions behind them.
 *
 * Routes:
 *   - index()  → /admin/google-maps-embed/
 *   - add()    → /admin/google-maps-embed/add/
 *   - edit()   → /admin/google-maps-embed/edit/?id=N
 *   - action() → /admin/google-maps-embed/action/      (save, delete, restore, permanently_delete)
 */
class GoogleMapsEmbedController extends AdminController
{
    private const RECORD_TYPE = 'google_maps_embed';

    public function index(): void
    {
        $maps = new GoogleMapsEmbed($this->database());

        $this->data['admin']['isAdmin'] = $this->isAdmin();
        $this->data['admin']['maps'] = \array_map($this->formatMap(...), $maps->listAll());
        $this->data['admin']['recentMaps'] = \array_map($this->formatRecentMap(...), $maps->listRecent());
        $this->data['admin']['deletedMaps'] = \array_map($this->formatMap(...), $maps->listDeleted());
        $this->data['admin']['lists'] = require __DIR__ . '/../lists/google-maps-embeds.php';
        $this->data['admin']['activeEditors'] = $this->activeEditors(self::RECORD_TYPE);

        $this->setView('google-maps-embed/index.phtml');
    }

    public function add(): void
    {
        $this->osmium->clearStashedQuerystring();
        $this->prepareFormData(id: 0, map: null);
        $this->setView('google-maps-embed/add.phtml');
    }

    public function edit(): void
    {
        $id = (int) $this->osmium->getStashedParam(key: 'id', default: 0); // Core moves query params out of $_GET
        $this->osmium->clearStashedQuerystring();
        $map = $id ? (new GoogleMapsEmbed($this->database()))->getById($id) : null;
        $isMissing = !$map || $map['deleted_at'] !== null;
        if ($isMissing) $this->redirect('google-maps-embed/');

        $this->openRecord(recordType: self::RECORD_TYPE, recordId: $id);
        $this->prepareFormData(id: $id, map: $map);
        $this->setView('google-maps-embed/edit.phtml');
    }

    /** @param array<string, mixed>|null $map */
    private function prepareFormData(int $id, ?array $map): void
    {
        $this->data['admin']['map'] = [
            'id' => $id,
            'name' => $map['name'] ?? '',
            'slug' => $map['slug'] ?? '',
            'embedUrl' => $map['embed_url'] ?? '',
        ];
        $this->data['admin']['showSavedMessage'] = $this->consumeSavedFlag();
    }

    private function consumeSavedFlag(): bool
    {
        $wasSaved = isset($_SESSION['google_maps_embed_saved']);
        unset($_SESSION['google_maps_embed_saved']);

        return $wasSaved;
    }

    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        if (!$isPost) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $action = $input['action'] ?? '';

        $this->handlePresence(action: $action, input: $input, recordType: self::RECORD_TYPE);

        $csrfValid = $this->admin->auth->validateCsrfJson($input);
        if (!$csrfValid) $this->admin->jsonError('Invalid request token. Please refresh and try again.');

        $id = (int) ($input['id'] ?? 0);

        try {
            $result = match ($action) {
                'save' => $this->save(id: $id, input: $input),
                'delete' => $this->deleteMap($id),
                'restore' => $this->restoreMap($id),
                'permanently_delete' => $this->permanentlyDeleteMap($id),
                default => throw new \InvalidArgumentException('Unknown action'),
            };

            $this->admin->jsonSuccess($result);
        } catch (\Exception $e) {
            $this->admin->jsonError($e->getMessage());
        }
    }

    // =========================================================================
    // Action helpers
    // =========================================================================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function save(int $id, array $input): array
    {
        $name = \trim((string) ($input['name'] ?? ''));
        $nameMissing = $name === '';
        if ($nameMissing) throw new \InvalidArgumentException('Name is required');

        $typedSlug = (string) ($input['slug'] ?? '');
        $slug = GoogleMapsEmbedText::slug($typedSlug !== '' ? $typedSlug : $name);
        $slugMissing = $slug === '';
        if ($slugMissing) throw new \InvalidArgumentException('Slug is required');

        $embedUrl = \trim((string) ($input['embed_url'] ?? ''));
        $urlInvalid = !GoogleMapsEmbedText::isValidEmbedUrl($embedUrl);
        if ($urlInvalid) throw new \InvalidArgumentException('The URL must start with https://www.google.com/maps/embed - copy only the src value from the Google Maps embed code.');

        $maps = new GoogleMapsEmbed($this->database());
        $slugTaken = $maps->slugTaken(slug: $slug, excludeId: $id);
        if ($slugTaken) throw new \InvalidArgumentException('Another map (possibly a deleted one) already uses that slug');

        $existing = $id ? $maps->getById($id) : null;
        $isGone = $id && (!$existing || $existing['deleted_at'] !== null);
        if ($isGone) throw new \InvalidArgumentException('Map not found');

        if ($existing) {
            $maps->update(id: $id, name: $name, slug: $slug, embedUrl: $embedUrl);
        } else {
            $id = $maps->create(name: $name, slug: $slug, embedUrl: $embedUrl);
        }

        $this->logChange(action: $existing ? 'Updated' : 'Created', id: $id, name: $name);
        $_SESSION['google_maps_embed_saved'] = true;

        return ['success' => true, 'id' => $id];
    }

    /**
     * Soft delete: a restore brings the map back
     * @return array<string, mixed>
     */
    private function deleteMap(int $id): array
    {
        $maps = new GoogleMapsEmbed($this->database());
        $map = $maps->getById($id);
        $isLive = $map && $map['deleted_at'] === null;
        if (!$isLive) throw new \InvalidArgumentException('Map not found');

        $maps->softDelete($id);
        $this->logChange(action: 'Deleted', id: $id, name: (string) $map['name']);

        return ['success' => true];
    }

    /** @return array<string, mixed> */
    private function restoreMap(int $id): array
    {
        $maps = new GoogleMapsEmbed($this->database());
        $map = $maps->getById($id);
        $isDeleted = $map && $map['deleted_at'] !== null;
        if (!$isDeleted) throw new \InvalidArgumentException('Deleted map not found');

        $maps->restore($id);
        $this->logChange(action: 'Restored', id: $id, name: (string) $map['name']);

        return ['success' => true];
    }

    /**
     * Admins only, and only from the bin
     * @return array<string, mixed>
     */
    private function permanentlyDeleteMap(int $id): array
    {
        $notAdmin = !$this->isAdmin();
        if ($notAdmin) throw new \RuntimeException('Permission denied');

        $maps = new GoogleMapsEmbed($this->database());
        $map = $maps->getById($id);
        $isDeleted = $map && $map['deleted_at'] !== null;
        if (!$isDeleted) throw new \InvalidArgumentException('Deleted map not found');

        $maps->delete($id);
        $this->logChange(action: 'Permanently deleted', id: $id, name: (string) $map['name']);

        return ['success' => true];
    }

    // =========================================================================
    // Formatting
    // =========================================================================

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function formatMap(array $map): array
    {
        $updated = $map['updated_at'] ?? $map['deleted_at'] ?? null;

        return $map + [
            'edit_url' => $this->getBasePath() . 'google-maps-embed/edit/?id=' . (int) $map['id'],
            'date_label' => $updated ? \date('j M Y', \strtotime($updated)) : '',
            'date_sort' => (string) $updated,
        ];
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function formatRecentMap(array $map): array
    {
        $changed = \max($map['updated_at'] ?? '', $map['deleted_at'] ?? '', $map['created_at']);

        return $this->formatMap($map) + ['updated_label' => \date('j M Y, g:ia', (\strtotime((string) $changed) ?: 0))];
    }

    private function logChange(string $action, int $id, string $name): void
    {
        $this->admin->model->changelog->log(
            description: $action . ': Google Maps Embed ' . $name,
            recordType: self::RECORD_TYPE,
            recordId: $id,
        );
    }

    private function database(): OsmiumPDO
    {
        $database = $this->osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) {
            throw new \LogicException('Database is not available.');
        }

        return $database;
    }
}
