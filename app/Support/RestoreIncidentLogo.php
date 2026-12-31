<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RestoreIncidentLogo
{
    public const MEDIA_PATH = 'logos/HLVX7XipiUbLhkM41nVr3Nc52VQxxgGHQboBERfX.png';

    public const REPLACEMENT_PATH = 'logos/sanjusto-principal-restaurado-20261202.png';

    public const ORIGINAL_SHA256 = 'c15dd295cbfbe54eb36165958dc9cc225b6ba30fe9f3e96cf0b970ee3b3216ab';

    public function __construct(
        private string $publicRoot,
        private string $privateRoot,
        private string $originalPath,
        private string $incidentHash = MediaUploadRules::INCIDENT_SHA256,
        private string $replacementHash = self::ORIGINAL_SHA256,
    ) {}

    public function plan(): array
    {
        $root = realpath($this->publicRoot);
        if ($root === false || ! is_dir($root) || realpath($root.'/logos') !== $root.'/logos') {
            throw new RuntimeException('La carpeta pública de logos no está disponible o contiene enlaces. No se modificó nada.');
        }
        $source = $root.'/'.self::MEDIA_PATH;
        $destination = $root.'/'.self::REPLACEMENT_PATH;
        foreach ([$source, $destination] as $path) {
            if (is_link($path) || (file_exists($path) && (! is_file($path) || realpath($path) !== $path))) {
                throw new RuntimeException('El archivo no es una ruta regular directa. No se modificó nada.');
            }
        }

        $rows = DB::table('logos')->where('logo_principal', self::MEDIA_PATH)->limit(2)->get();
        if (! is_file($source) && $rows->isEmpty()) {
            if (DB::table('logos')->where('logo_principal', self::REPLACEMENT_PATH)->count() === 1
                && $this->matches($destination, $this->replacementHash)
                && $this->references() === []) {
                return ['state' => 'already_restored', 'replacement_path' => self::REPLACEMENT_PATH];
            }
            throw new RuntimeException('El logo ya no está en el estado identificado. No se sobrescribió ninguna imagen.');
        }
        if ($rows->count() !== 1) {
            throw new RuntimeException('Se esperaba exactamente un logo principal con la ruta identificada. Revisión manual requerida.');
        }
        if (! $this->matches($source, $this->incidentHash)) {
            throw new RuntimeException('El PNG publicado no coincide con el hash identificado. No se modificó nada.');
        }
        $row = (array) $rows->first();
        $this->assertOnlyReference($row['id']);
        if (! $this->matches($this->originalPath, $this->replacementHash)) {
            throw new RuntimeException('La imagen de reemplazo no coincide con el logo original verificado. No se modificó nada.');
        }
        if (file_exists($destination) && ! $this->matches($destination, $this->replacementHash)) {
            throw new RuntimeException('La ruta nueva ya contiene otro archivo. No se sobrescribió.');
        }

        return [
            'state' => 'ready', 'media_path' => self::MEDIA_PATH, 'sha256' => $this->incidentHash,
            'bytes' => filesize($source), 'mtime_utc' => gmdate('c', filemtime($source)),
            'replacement_path' => self::REPLACEMENT_PATH, 'replacement_sha256' => $this->replacementHash,
            'row' => $row,
        ];
    }

    private function matches(string $path, string $hash): bool
    {
        clearstatcache(true, $path);

        return is_file($path) && ! is_link($path) && is_readable($path)
            && filesize($path) <= 65536
            && hash_file('sha256', $path) === $hash;
    }

    private function references(): array
    {
        $references = [];
        foreach ([
            'logos' => ['logo_principal', 'logo_secundario', 'logo_tres'],
            'nosotros_banners' => ['media'],
            'banner_portadas' => ['image_banner', 'custom_image_es', 'image_seccion_uno', 'image_seccion_dos'],
            'comercio_exteriors' => ['image_seccion_dos', 'image_seccion_tres', 'image_seccion_tres_dos', 'image_seccion_tres_tres'],
            'imagen_productos' => ['image'], 'sliders' => ['media'], 'nosotros' => ['media_banner'],
            'calidads' => ['logos'],
        ] as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (array_intersect($fields, Schema::getColumnListing($table)) as $field) {
                foreach (DB::table($table)->where($field, self::MEDIA_PATH)->limit(2)->pluck('id') as $id) {
                    $references[] = ['table' => $table, 'field' => $field, 'id' => $id];
                }
            }
        }

        return $references;
    }

    private function assertOnlyReference(int|string $id): void
    {
        $references = $this->references();
        if (count($references) !== 1 || $references[0]['table'] !== 'logos'
            || $references[0]['field'] !== 'logo_principal' || (string) $references[0]['id'] !== (string) $id) {
            throw new RuntimeException('Hay otras referencias al PNG identificado. No se cambió ni retiró ningún archivo.');
        }
    }

    private function evidenceDirectory(): string
    {
        $parent = realpath(dirname($this->privateRoot));
        if (! str_starts_with($this->privateRoot, '/') || is_link($this->privateRoot) || $parent === false) {
            throw new RuntimeException('El respaldo necesita una ruta privada absoluta sin enlaces.');
        }
        $private = $parent.'/'.basename($this->privateRoot);
        foreach ([$this->publicRoot, public_path(), dirname(base_path()).'/public_html', dirname(base_path()).'/www'] as $published) {
            $published = realpath($published);
            if ($published !== false && ($private === $published || str_starts_with($private, $published.'/'))) {
                throw new RuntimeException('No se permite guardar evidencia dentro de una carpeta publicada.');
            }
        }
        if ((! is_dir($private) && ! mkdir($private, 0700)) || (fileperms($private) & 0077) !== 0) {
            throw new RuntimeException('No se pudo preparar una carpeta privada con permisos 0700.');
        }
        $directory = $private.'/logo-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('No se pudo crear el respaldo de esta operación.');
        }

        return $directory;
    }

    protected function installReplacement(string $source, string $destination): void
    {
        if (file_exists($destination)) {
            if (! $this->matches($destination, $this->replacementHash)) {
                throw new RuntimeException('La ruta de reemplazo cambió. No se sobrescribió.');
            }

            return;
        }
        $temporary = $destination.'.restoring-'.bin2hex(random_bytes(8));
        $output = fopen($temporary, 'x');
        if ($output === false) {
            throw new RuntimeException('No se pudo preparar el logo original. La base de datos sigue intacta.');
        }
        try {
            $input = fopen($source, 'rb');
            if ($input === false) {
                throw new RuntimeException('No se pudo leer el logo original. La base de datos sigue intacta.');
            }
            try {
                if (stream_copy_to_stream($input, $output) !== filesize($source) || ! fflush($output)) {
                    throw new RuntimeException('La copia del logo original quedó incompleta. La base de datos sigue intacta.');
                }
            } finally {
                fclose($input);
            }
            if (! $this->matches($temporary, $this->replacementHash) || ! chmod($temporary, 0644)) {
                throw new RuntimeException('No se pudo verificar el logo original. La base de datos sigue intacta.');
            }
            // link() publica un archivo completo y falla si otro proceso creó
            // el destino; nunca reemplaza silenciosamente un archivo existente.
            if (! link($temporary, $destination)) {
                throw new RuntimeException('No se pudo publicar el logo original sin sobrescribir archivos. La base de datos sigue intacta.');
            }
        } finally {
            fclose($output);
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function apply(): array
    {
        $plan = $this->plan();
        if ($plan['state'] === 'already_restored') {
            return $plan;
        }
        $root = realpath($this->publicRoot);
        $source = $root.'/'.self::MEDIA_PATH;
        $destination = $root.'/'.self::REPLACEMENT_PATH;
        $directory = $this->evidenceDirectory();
        $oldMask = umask(0077);
        try {
            $backup = $directory.'/evidence-copy.png';
            if (! copy($source, $backup) || ! chmod($backup, 0600) || ! $this->matches($backup, $this->incidentHash)) {
                throw new RuntimeException('No se pudo verificar la evidencia privada. La base de datos sigue intacta.');
            }
            $json = json_encode(['operation' => 'restore_known_header_logo', 'recorded_at_utc' => gmdate('c'), 'plan' => $plan], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
            $manifest = $directory.'/manifest.json';
            if (file_put_contents($manifest, $json, LOCK_EX) !== strlen($json) || ! chmod($manifest, 0600)) {
                throw new RuntimeException('No se pudo guardar el registro original. La base de datos sigue intacta.');
            }
            $this->installReplacement($this->originalPath, $destination);
            DB::transaction(function () use ($plan, $source, $destination) {
                $row = DB::table('logos')->where('id', $plan['row']['id'])->lockForUpdate()->first();
                foreach (['logo_principal', 'logo_secundario', 'logo_tres', 'updated_at'] as $field) {
                    if (! $row || $row->{$field} !== $plan['row'][$field]) {
                        throw new RuntimeException('Los logos cambiaron durante la operación. No se sobrescribió el registro.');
                    }
                }
                $this->assertOnlyReference($row->id);
                if (! $this->matches($source, $this->incidentHash) || ! $this->matches($destination, $this->replacementHash)) {
                    throw new RuntimeException('Un archivo cambió durante la operación. No se actualizó el registro.');
                }
                DB::table('logos')->where('id', $row->id)->where('logo_principal', self::MEDIA_PATH)
                    ->update(['logo_principal' => self::REPLACEMENT_PATH, 'updated_at' => now()]);
            });

            // El cambio de DB ya está confirmado. Un fallo de FS no debe volver
            // a publicar el contenido retirado; conservar evidencia y avisar.
            if (! $this->matches($source, $this->incidentHash)) {
                throw new RuntimeException('El logo legítimo ya está activo, pero el PNG anterior cambió. Evidencia en '.$directory.'; revisar manualmente.');
            }
            $quarantined = $directory.'/quarantined-original.png';
            if (! rename($source, $quarantined)) {
                throw new RuntimeException('El logo legítimo ya está activo, pero el PNG anterior sigue publicado. Evidencia en '.$directory.'; revisar permisos.');
            }
            if (file_exists($source) || ! $this->matches($quarantined, $this->incidentHash) || ! chmod($quarantined, 0600)) {
                throw new RuntimeException('El logo legítimo ya está activo; la cuarentena requiere revisión. Evidencia en '.$directory.'.');
            }
            SecurityAudit::record('incident.logo_restored', null, ['target_type' => 'logos', 'target_id' => $plan['row']['id'], 'changed_fields' => ['logo_principal'], 'outcome' => 'success']);

            return ['state' => 'restored', 'evidence_directory' => $directory,
                'replacement_path' => self::REPLACEMENT_PATH, 'public_file_removed' => true,
                'note' => 'Se restauró únicamente el logo principal identificado y se conservó el PNG retirado como evidencia privada.'];
        } finally {
            umask($oldMask);
        }
    }
}
