<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class IncidentContainment
{
    public const MEDIA_PATH = 'images/ChvLz9hxaXj07EprvnctwQVQqeO44NrnmAAxTi4I.png';

    public function __construct(private string $publicRoot, private string $privateRoot, private string $expectedHash = MediaUploadRules::INCIDENT_SHA256) {}

    public function plan(): array
    {
        $root = realpath($this->publicRoot);
        if ($root === false || ! is_dir($root)) {
            throw new RuntimeException('El disco público local no está disponible. No se modificó nada.');
        }
        $path = $root.'/'.self::MEDIA_PATH;
        if (is_link($path) || (file_exists($path) && realpath($path) !== $path)) {
            throw new RuntimeException('El archivo no es una ruta regular directa. Requiere revisión manual.');
        }
        $row = DB::table('nosotros_banners')->where('id', 1)->first();
        if (! $row) {
            throw new RuntimeException('No se encontró el registro esperado de Nosotros.');
        }
        $isTarget = $row->media === self::MEDIA_PATH;
        if (! is_file($path)) {
            if ($isTarget) {
                throw new RuntimeException('La base apunta al archivo, pero no se pudo respaldar. No se modificó nada.');
            }

            return ['state' => 'already_absent', 'hide_banner' => false, 'quarantine_file' => false, 'media_path' => self::MEDIA_PATH];
        }
        if (! is_readable($path) || filesize($path) > 65536 || hash_file('sha256', $path) !== $this->expectedHash) {
            throw new RuntimeException('El contenido ya no coincide con el PNG identificado. No se modificó nada.');
        }

        // Never break another record silently. Resolve unexpected reuse first.
        $references = [];
        foreach ([
            'nosotros_banners' => ['media'],
            'banner_portadas' => ['image_banner', 'custom_image_es', 'image_seccion_uno', 'image_seccion_dos'],
            'logos' => ['logo_principal', 'logo_secundario', 'logo_tres'],
            'comercio_exteriors' => ['image_seccion_dos', 'image_seccion_tres', 'image_seccion_tres_dos', 'image_seccion_tres_tres'],
            'imagen_productos' => ['image'],
            'sliders' => ['media'],
            'nosotros' => ['media_banner'],
        ] as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            foreach (array_intersect($fields, $columns) as $field) {
                foreach (DB::table($table)->where($field, self::MEDIA_PATH)->limit(20)->pluck('id') as $id) {
                    if ($table !== 'nosotros_banners' || (int) $id !== 1 || $field !== 'media') {
                        $references[] = ['table' => $table, 'id' => $id, 'field' => $field];
                    }
                }
            }
        }
        if ($references !== []) {
            throw new RuntimeException('Hay otras referencias al mismo archivo. Revisión manual requerida; no se modificó nada.');
        }

        return ['state' => 'ready', 'hide_banner' => $isTarget, 'quarantine_file' => true,
            'media_path' => self::MEDIA_PATH, 'sha256' => $this->expectedHash,
            'bytes' => filesize($path), 'mtime_utc' => gmdate('c', filemtime($path)),
            'row' => ['id' => $row->id, 'media' => $row->media, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at]];
    }

    private function privateDirectory(): string
    {
        if (! str_starts_with($this->privateRoot, '/') || is_link($this->privateRoot)) {
            throw new RuntimeException('El respaldo debe estar en una ruta privada absoluta, sin enlaces.');
        }
        $parent = realpath(dirname($this->privateRoot));
        if ($parent === false) {
            throw new RuntimeException('La carpeta padre del respaldo no está disponible.');
        }
        $private = $parent.'/'.basename($this->privateRoot);
        foreach ([$this->publicRoot, public_path(), dirname(base_path()).'/public_html', dirname(base_path()).'/www'] as $published) {
            $published = realpath($published);
            if ($published !== false && ($private === $published || str_starts_with($private, $published.'/'))) {
                throw new RuntimeException('No se permite guardar evidencia dentro de una carpeta publicada.');
            }
        }
        if (! is_dir($private) && ! mkdir($private, 0700)) {
            throw new RuntimeException('No se pudo crear la carpeta privada.');
        }
        if ((fileperms($private) & 0077) !== 0) {
            throw new RuntimeException('La carpeta privada tiene permisos demasiado amplios.');
        }
        $run = $private.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
        if (! mkdir($run, 0700)) {
            throw new RuntimeException('No se pudo crear el respaldo de esta operación.');
        }

        return $run;
    }

    public function apply(): array
    {
        $plan = $this->plan();
        if ($plan['state'] === 'already_absent') {
            return $plan;
        }
        $source = realpath($this->publicRoot).'/'.self::MEDIA_PATH;
        $directory = $this->privateDirectory();
        $backup = $directory.'/evidence-copy.png';
        $oldMask = umask(0077);
        try {
            if (! copy($source, $backup) || ! chmod($backup, 0600) || hash_file('sha256', $backup) !== $this->expectedHash) {
                throw new RuntimeException('No se pudo verificar el respaldo. No se cambió el banner.');
            }
            $manifest = $directory.'/manifest.json';
            $handle = fopen($manifest, 'x');
            if ($handle === false) {
                throw new RuntimeException('No se pudo guardar la evidencia. No se cambió el banner.');
            }
            try {
                chmod($manifest, 0600);
                $json = json_encode(['operation' => 'quarantine_known_banner', 'recorded_at_utc' => gmdate('c'), 'plan' => $plan], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
                if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                    throw new RuntimeException('Respaldo de metadatos incompleto. No se cambió el banner.');
                }
            } finally {
                fclose($handle);
            }
            DB::transaction(function () use ($plan) {
                $current = DB::table('nosotros_banners')->where('id', 1)->lockForUpdate()->first();
                if (! $current || $current->media !== $plan['row']['media'] || $current->updated_at !== $plan['row']['updated_at']) {
                    throw new RuntimeException('El banner cambió durante el diagnóstico. No se sobrescribió.');
                }
                if ($plan['hide_banner']) {
                    DB::table('nosotros_banners')->where('id', 1)->update(['media' => null, 'updated_at' => now()]);
                }
            });

            // DB/FS cannot be committed atomically. Never republish the banner on FS failure.
            clearstatcache(true, $source);
            if (! is_file($source) || is_link($source) || hash_file('sha256', $source) !== $this->expectedHash) {
                throw new RuntimeException('El banner fue retirado del registro, pero el archivo cambió. Conservar respaldo y revisar manualmente.');
            }
            $quarantined = $directory.'/quarantined-original.png';
            if (! rename($source, $quarantined)) {
                throw new RuntimeException('El banner fue retirado, pero el archivo sigue publicado. No se borró nada; revisar permisos del hosting.');
            }
            clearstatcache(true, $source);
            if (file_exists($source) || hash_file('sha256', $quarantined) !== $this->expectedHash) {
                throw new RuntimeException('Verificación de cuarentena incompleta. Existe respaldo privado; revisar antes de continuar.');
            }
            chmod($quarantined, 0600);
            SecurityAudit::record('incident.contained', null, ['target_type' => 'nosotros_banner', 'target_id' => 1, 'changed_fields' => ['media'], 'outcome' => 'success']);

            return ['state' => 'contained', 'evidence_directory' => $directory, 'banner_hidden' => $plan['hide_banner'], 'public_file_removed' => true,
                'note' => 'El PNG se conserva fuera de la web; no se tocaron otras imágenes, productos ni sesiones de clientes.'];
        } finally {
            umask($oldMask);
        }
    }
}
