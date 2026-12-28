<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Agent\AgentClient;
use NimVor\Database\Connection;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;

/**
 * Catalog applications an administrator added. Only the Compose file and its wording are stored; what the person is
 * asked comes from the file's ${VARIABLES}. The file passes the same check as any Compose application before it is
 * kept, and again every time it is deployed.
 */
final class ContainerCustomTemplates
{
    private const MAX_BYTES = 65536;

    public function __construct(private readonly Connection $db, private readonly AgentClient $agent, private readonly AuditLogger $audit)
    {
    }

    /** @return array<string, array<string, mixed>> in the shape of the built-in templates, by slug */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT * FROM container_templates ORDER BY title') as $row) {
            $out[(string) $row['slug']] = self::shape($row);
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function get(string $slug): ?array
    {
        return $this->db->fetch('SELECT * FROM container_templates WHERE slug = ?', [$slug]);
    }

    /** @return list<array<string, mixed>> one field for each ${VARIABLE}: its kind follows its name */
    public static function fields(string $compose): array
    {
        preg_match_all('/(?<!\$)\$\{([A-Za-z_][A-Za-z0-9_]{0,63})(?::?-([^}]*))?\}/', $compose, $found, PREG_SET_ORDER);
        $fields = [];
        foreach ($found as $m) {
            $key = $m[1];
            if (isset($fields[$key])) {
                continue;
            }
            $label = ucfirst(strtolower(str_replace('_', ' ', $key)));
            $type = preg_match('/(PASSWORD|SECRET)$/i', $key) === 1 ? 'password' : (preg_match('/PORT$/i', $key) === 1 ? 'port' : 'text');
            $fields[$key] = ['key' => $key, 'label' => $label, 'type' => $type, 'help' => '']
                + ($type === 'text' ? ['default' => $m[2] ?? '', 'pattern' => '[A-Za-z0-9_.@:/ -]{1,120}'] : []);
        }
        return array_values($fields);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function shape(array $row): array
    {
        $compose = (string) $row['compose'];
        $fields = self::fields($compose);
        $ports = array_values(array_filter($fields, static fn (array $f): bool => $f['type'] === 'port'));
        preg_match_all('/^\s+image:\s*(?:&\w+\s+)?(\S+)/m', $compose, $images);
        preg_match_all('/^  ([A-Za-z0-9_.-]+):\s*(?:\{\})?\s*$/m', (string) strstr($compose, "\nvolumes:"), $volumes);
        return [
            'slug' => (string) $row['slug'], 'title' => (string) $row['title'], 'description' => (string) $row['description'],
            'category' => (string) $row['category'], 'compose' => $compose, 'fields' => $fields, 'custom' => true,
            'logo' => null, 'icon' => 'box-seam', 'image' => implode(', ', array_unique($images[1])), 'needs' => 'Added by an administrator.',
            'storage' => $volumes[1], 'web_port' => $ports[0]['key'] ?? '', 'websocket' => false, 'runtimes' => ['docker'],
        ];
    }

    /**
     * Adds an application, or changes one that was added. A built-in one cannot be changed.
     *
     * @param array<string, string> $input slug, title, description, category, compose
     * @throws ValidationException|UserFacingException
     */
    public function save(array $input, bool $new, int $actorId): string
    {
        $slug = strtolower(trim($input['slug'] ?? ''));
        $title = trim($input['title'] ?? '');
        $description = trim((string) preg_replace('/\s+/', ' ', $input['description'] ?? ''));
        $category = $input['category'] ?? '';
        $compose = rtrim(str_replace("\r\n", "\n", $input['compose'] ?? '')) . "\n";
        $errors = [];
        if (preg_match('/^[a-z][a-z0-9-]{1,29}$/D', $slug) !== 1) {
            $errors['slug'] = '2 to 30 small letters, digits and dashes, starting with a letter.';
        } elseif ($new && ContainerTemplateCatalog::find($slug) !== null) {
            $errors['slug'] = 'An application with that short name already exists.';
        } elseif (!$new && $this->get($slug) === null) {
            throw new UserFacingException('Only applications you added can be changed.', '', '', 404);
        }
        if ($title === '' || mb_strlen($title) > 60) {
            $errors['title'] = 'Give a name of at most 60 characters.';
        }
        if (mb_strlen($description) > 300) {
            $errors['description'] = 'At most 300 characters.';
        }
        if (!isset(ContainerTemplateCatalog::CATEGORIES[$category])) {
            $errors['category'] = 'Choose a category.';
        }
        if (trim($compose) === '' || strlen($compose) > self::MAX_BYTES) {
            $errors['compose'] = 'Give a compose file of at most 64 KB.';
        } elseif (preg_match('/^services:\s*$/m', $compose) !== 1) {
            $errors['compose'] = 'The file needs a “services:” section.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        // Checked with made-up values, the way it would be deployed.
        $env = '';
        foreach (self::fields($compose) as $i => $f) {
            $env .= $f['key'] . '=' . match ($f['type']) {
                'password' => ContainerTemplateCatalog::password(),
                'port' => (string) (20000 + $i),
                default => (string) ($f['default'] !== '' ? $f['default'] : 'value'),
            } . "\n";
        }
        $check = (array) json_decode((string) json_encode($this->agent->call('compose.validate', ['name' => 'tpl-' . $slug, 'yaml' => $compose, 'env' => $env, 'owner' => (string) $actorId, 'allow_public' => false], 90)), true);
        if (($check['errors'] ?? []) !== []) {
            throw new ValidationException(['compose' => implode(' ', array_map('strval', (array) $check['errors']))]);
        }

        $now = gmdate('c');
        $this->db->run(
            'INSERT INTO container_templates (slug, title, description, category, compose, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(slug) DO UPDATE SET title = excluded.title, description = excluded.description, category = excluded.category, compose = excluded.compose, updated_at = excluded.updated_at',
            [$slug, $title, $description, $category, $compose, $now, $now]
        );
        $this->audit->record($new ? 'container_template.add' : 'container_template.change', 'container_template', $slug, AuditLogger::SUCCESS, [], $actorId);
        return $slug;
    }

    /** @throws UserFacingException while an application made from it exists */
    public function delete(string $slug, int $actorId): void
    {
        if ($this->get($slug) === null) {
            throw new UserFacingException('Only applications you added can be deleted.', '', '', 404);
        }
        $used = (int) $this->db->scalar('SELECT COUNT(*) FROM compose_apps WHERE template = ?', [$slug]);
        if ($used > 0) {
            throw new UserFacingException($used . ' deployed application(s) were made from it.', '', 'Withdraw it from accounts instead, or remove them first.', 409);
        }
        $this->db->transaction(function () use ($slug): void {
            $this->db->run('DELETE FROM container_templates WHERE slug = ?', [$slug]);
            $this->db->run('DELETE FROM container_catalog WHERE slug = ?', [$slug]);
            $this->db->run('DELETE FROM plan_container_apps WHERE slug = ?', [$slug]);
        });
        $this->audit->record('container_template.delete', 'container_template', $slug, AuditLogger::SUCCESS, [], $actorId);
    }
}
