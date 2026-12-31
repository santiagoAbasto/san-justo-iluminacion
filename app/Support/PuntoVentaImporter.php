<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

class PuntoVentaImporter
{
    private const MAX_DATA_ROWS = 10000;

    private const MAX_SHEET_ROWS = 50000;

    private const MAX_ERRORS = 20;

    public function run(string $path, bool $apply = false, bool $updateOnly = false, array $confirmedProvinceIds = []): array
    {
        foreach ($confirmedProvinceIds as $id) {
            if (! is_int($id) || $id <= 0) {
                $this->invalid(['Los IDs de corrección de provincia deben ser enteros positivos.']);
            }
        }
        if (count($confirmedProvinceIds) !== count(array_unique($confirmedProvinceIds))) {
            $this->invalid(['No repitas IDs al confirmar correcciones de provincia.']);
        }
        [$records, $blankRows, $duplicateRows, $warnings] = $this->read($path);
        $columns = Schema::getColumnListing('punto_ventas');
        $provinces = $this->provinceNames();
        $localities = $this->localityNames($provinces);

        $execute = function () use ($records, $blankRows, $duplicateRows, $warnings, $columns, $provinces, $localities, $apply, $updateOnly, $confirmedProvinceIds): array {
            $query = DB::table('punto_ventas')->orderBy('id');
            $snapshot = ($apply ? $query->lockForUpdate() : $query)->get()->all();
            $operations = $this->resolve($records, $snapshot, $provinces, $localities, $confirmedProvinceIds, $updateOnly && $confirmedProvinceIds !== []);
            if ($updateOnly && in_array('created', array_column($operations, 'state'), true)) {
                $this->invalid(['Se pidió solo actualizar, pero alguna fila requiere crear una sucursal. No se guardaron cambios; revisá nombres, direcciones, localidades y provincias.']);
            }
            if ($updateOnly && $confirmedProvinceIds !== []) {
                $scopeErrors = [];
                foreach ($operations as $operation) {
                    if ($operation['state'] === 'updated'
                        && (! in_array((int) $operation['id'], $confirmedProvinceIds, true)
                            || array_keys($operation['values']) !== ['provincia'])) {
                        $scopeErrors[] = 'ID '.(int) $operation['id'].': campos propuestos: '.implode(', ', array_keys($operation['values'])).'. Esta confirmación solo permite cambiar la provincia de los IDs indicados; no se guardó ningún cambio.';
                    }
                }
                if ($scopeErrors !== []) {
                    $this->invalid(array_slice($scopeErrors, 0, self::MAX_ERRORS));
                }
            }
            $summary = [
                'state' => $apply ? 'imported' : 'planned',
                'created' => 0, 'updated' => 0, 'unchanged' => 0,
                'blank_rows' => $blankRows, 'duplicate_rows' => $duplicateRows,
                'warnings' => $warnings, 'backup_path' => null,
            ];
            if ($confirmedProvinceIds !== []) {
                $summary['province_corrections'] = array_values(array_filter(array_column($operations, 'province_correction')));
            }
            foreach ($operations as $operation) {
                $summary[$operation['state']]++;
            }
            if (! $apply || ($summary['created'] === 0 && $summary['updated'] === 0)) {
                return $summary;
            }

            // Toda la planilla y sus identidades ya fueron verificadas. El
            // respaldo debe estar completo antes de la primera escritura SQL.
            $summary['backup_path'] = $this->backup($snapshot);
            $now = now();
            foreach ($operations as $operation) {
                if ($operation['state'] === 'unchanged') {
                    continue;
                }
                $values = $operation['values'];
                if (in_array('updated_at', $columns, true)) {
                    $values['updated_at'] = $now;
                }
                if ($operation['state'] === 'created') {
                    if (in_array('created_at', $columns, true)) {
                        $values['created_at'] = $now;
                    }
                    DB::table('punto_ventas')->insert($values);
                } else {
                    DB::table('punto_ventas')->where('id', $operation['id'])->update($values);
                }
            }

            return $summary;
        };

        // La lectura bloqueante se repite dentro de la transacción: una
        // coincidencia ambigua nunca aplica un subconjunto de la importación.
        return $apply ? DB::transaction($execute) : $execute();
    }

    private function read(string $path): array
    {
        $spreadsheet = null;
        try {
            $reader = IOFactory::createReaderForFile($path);
            foreach ($reader->listWorksheetInfo($path) as $sheetInfo) {
                if ($sheetInfo['totalRows'] > self::MAX_SHEET_ROWS || $sheetInfo['totalColumns'] > 64) {
                    $this->invalid(['La planilla excede el área admitida. Eliminá las filas o columnas sobrantes antes de importarla.']);
                }
            }
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getActiveSheet();
            if ($sheet->getHighestRow() > self::MAX_SHEET_ROWS) {
                $this->invalid(['La hoja activa excede el área admitida para importar.']);
            }
            $headers = [
                'A' => ['nombre'], 'B' => ['direccion'], 'C' => ['provincia'],
                'D' => ['ciudad', 'localidad'], 'E' => ['telefono'], 'F' => ['mail', 'email'],
                'G' => ['latitud', 'coordenadas'],
            ];
            $combinedCoordinates = Str::ascii($this->key($this->cell($sheet, 'G1'))) === 'coordenadas';
            $headers['H'] = $combinedCoordinates ? ['', 'longitud'] : ['longitud'];
            foreach ($headers as $column => $allowed) {
                $header = Str::ascii($this->key($this->cell($sheet, $column.'1')));
                if (! in_array($header, $allowed, true)) {
                    $this->invalid(["Encabezado inválido en {$column}1. Usá Nombre, Dirección, Provincia, Ciudad, Teléfono y Mail; después Latitud y Longitud, o Coordenadas en G con H vacío o Longitud."]);
                }
            }

            $records = [];
            $errors = [];
            $warnings = [];
            $blankRows = 0;
            $dataRows = 0;
            $lastRow = $sheet->getHighestRow();
            for ($row = 2; $row <= $lastRow; $row++) {
                try {
                    $cells = [];
                    foreach (range('A', 'H') as $column) {
                        $cells[$column] = $this->text($this->cell($sheet, $column.$row));
                    }
                    if (count(array_filter($cells, static fn ($value) => $value !== '')) === 0) {
                        $blankRows++;

                        continue;
                    }
                    $dataRows++;
                    if ($dataRows > self::MAX_DATA_ROWS) {
                        $this->invalid(['El archivo supera los 10.000 puntos de venta admitidos por importación.']);
                    }
                    $record = [
                        'row' => $row, 'nombre' => $cells['A'], 'direccion' => $cells['B'],
                        'provincia' => $cells['C'], 'localidad' => $cells['D'],
                        'telefono' => $cells['E'], 'email' => $cells['F'],
                    ];
                    $rowErrors = [];
                    foreach (['nombre' => 255, 'direccion' => 10000, 'provincia' => 255, 'localidad' => 255, 'telefono' => 255, 'email' => 255] as $field => $maximum) {
                        if (in_array($field, ['nombre', 'direccion', 'localidad'], true) && $record[$field] === '') {
                            $rowErrors[] = "Fila {$row}: falta {$field}.";
                        } elseif (mb_strlen($record[$field]) > $maximum) {
                            $rowErrors[] = "Fila {$row}: {$field} supera la longitud admitida.";
                        }
                    }
                    $rawLatitude = $sheet->cellExists('G'.$row) ? $sheet->getCell('G'.$row)->getCalculatedValue() : null;
                    $latitudeText = is_string($rawLatitude) ? $this->text($rawLatitude) : '';
                    $decimalComma = preg_match('/^[+-]?\d+,\d+$/D', $latitudeText) === 1;
                    $pair = $this->coordinatePair($rawLatitude);
                    // Se inspecciona el valor original, no el formato visual:
                    // los enteros históricos #,##0 deben seguir su ruta anterior.
                    $pairSyntax = is_string($rawLatitude) && ($pair !== null || strpbrk($latitudeText, ',();/') !== false);
                    $readPair = $combinedCoordinates || ($pairSyntax && (! $decimalComma || $cells['H'] === ''));
                    if ($readPair) {
                        if ($pair === null || ($decimalComma && ! $combinedCoordinates)) {
                            $rowErrors[] = "Fila {$row}: coordenadas inválidas o ambiguas. Pegá en G el formato -37.2460768, -56.97012496 (latitud, longitud), con punto decimal y H vacío; los límites son ±90 y ±180.";
                        } elseif ($cells['H'] !== '') {
                            $rowErrors[] = "Fila {$row}: G ya contiene latitud y longitud; dejá H vacío para evitar datos contradictorios.";
                        } else {
                            [$record['latitud'], $record['longitud']] = $pair;
                        }
                    } else {
                        foreach (['G' => ['latitud', 90], 'H' => ['longitud', 180]] as $column => [$field, $limit]) {
                            $coordinate = $this->coordinate($sheet, $column.$row, $limit);
                            if ($coordinate === null) {
                                $rowErrors[] = "Fila {$row}: {$field} inválida; usá una coordenada decimal entre -{$limit} y {$limit}.";
                            } else {
                                $record[$field] = $coordinate;
                            }
                        }
                    }
                    if ($rowErrors !== []) {
                        $errors = array_slice(array_merge($errors, $rowErrors), 0, self::MAX_ERRORS);
                    } else {
                        $records[] = $record;
                    }
                    if ($record['provincia'] === '') {
                        $warnings[] = "Fila {$row}: provincia vacía; se conservará la existente si hay una sucursal coincidente, o quedará sin provincia.";
                    }
                } catch (ValidationException $error) {
                    throw $error;
                } catch (Throwable) {
                    if (count($errors) < self::MAX_ERRORS) {
                        $errors[] = "Fila {$row}: no se pudieron leer sus valores. Revisá fórmulas y tipos de celda.";
                    }
                }
            }
            if ($errors !== []) {
                $this->invalid($errors);
            }
            if ($records === []) {
                $this->invalid(['La hoja activa no contiene puntos de venta para importar.']);
            }
            [$records, $duplicates] = $this->deduplicate($records);

            return [$records, $blankRows, $duplicates, $warnings];
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            $this->invalid(['No se pudo leer el Excel. Verificá que sea una planilla XLSX o XLS válida y que no esté protegida con contraseña.']);
        } finally {
            $spreadsheet?->disconnectWorksheets();
        }
    }

    private function cell(Worksheet $sheet, string $address): mixed
    {
        return $sheet->cellExists($address) ? $sheet->getCell($address)->getFormattedValue() : null;
    }

    private function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_scalar($value) || ! mb_check_encoding((string) $value, 'UTF-8')) {
            throw new \UnexpectedValueException('Invalid cell type');
        }

        return preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', (string) $value);
    }

    private function key(mixed $value): string
    {
        return mb_strtolower(preg_replace('/[\s\p{Z}]+/u', ' ', $this->text($value)), 'UTF-8');
    }

    private function physicalKey(array $record): string
    {
        return json_encode(array_map(fn ($field) => $this->key($record[$field] ?? ''), ['nombre', 'direccion', 'localidad']), JSON_THROW_ON_ERROR);
    }

    private function provinceKey(mixed $value): string
    {
        $key = Str::ascii($this->key($value));

        return in_array($key, ['caba', 'ciudad autonoma de buenos aires', 'capital federal'], true)
            ? 'capital federal' : $key;
    }

    private function locationKey(array $record): ?string
    {
        $coordinates = [];
        foreach (['latitud', 'longitud'] as $field) {
            $value = $record[$field] ?? null;
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return null;
            }
            $coordinates[] = number_format(round((float) $value, 8), 8, '.', '');
        }

        return json_encode([$this->key($record['nombre'] ?? ''), $this->key($record['direccion'] ?? ''), ...$coordinates], JSON_THROW_ON_ERROR);
    }

    private function coordinate(Worksheet $sheet, string $address, int $limit): ?string
    {
        if (! $sheet->cellExists($address)) {
            return null;
        }
        $cell = $sheet->getCell($address);
        $raw = $cell->getCalculatedValue();
        if (is_bool($raw) || $raw === null || ! is_scalar($raw)) {
            return null;
        }
        $text = $this->text($raw);
        if (preg_match('/^[+-]?\d+,\d+$/D', $text)) {
            $text = str_replace(',', '.', $text);
        }
        if (! is_numeric($text) || ! is_finite((float) $text)) {
            return null;
        }
        $number = (float) $text;
        if (abs($number) > $limit && floor($number) === $number
            && preg_match('/#[,.]#{2,}0/', $cell->getStyle()->getNumberFormat()->getFormatCode())) {
            // Compatibilidad con el Excel histórico: enteros escalados como
            // -42767033 se mostraban -42,767,033 y representan -42.767033.
            $formatted = $this->text($cell->getFormattedValue());
            if (preg_match('/^[+-]?\d{1,3}(?:[,.]\d{3})+$/D', $formatted)) {
                $parts = preg_split('/[,.]/', $formatted);
                $number = (float) (array_shift($parts).'.'.implode('', $parts));
            }
        }
        if (abs($number) > $limit) {
            return null;
        }

        return number_format(round($number, 8), 8, '.', '');
    }

    private function coordinatePair(mixed $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }
        $text = $this->text($value);
        if (str_starts_with($text, '(') && str_ends_with($text, ')')) {
            $text = $this->text(substr($text, 1, -1));
        }
        if (! preg_match('/^([+-]?\d+(?:\.\d+)?)[\s\p{Z}]*,[\s\p{Z}]*([+-]?\d+(?:\.\d+)?)$/Du', $text, $matches)) {
            return null;
        }
        $latitude = (float) $matches[1];
        $longitude = (float) $matches[2];
        if (! is_finite($latitude) || ! is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return [number_format(round($latitude, 8), 8, '.', ''), number_format(round($longitude, 8), 8, '.', '')];
    }

    private function compatibleProvince(array $first, array $second): bool
    {
        $firstProvince = $this->provinceKey($first['provincia'] ?? '');
        $secondProvince = $this->provinceKey($second['provincia'] ?? '');

        return $firstProvince === '' || $secondProvince === '' || $firstProvince === $secondProvince;
    }

    private function deduplicate(array $records): array
    {
        $groups = [];
        $duplicates = 0;
        $errors = [];
        foreach ($records as $record) {
            $key = $this->physicalKey($record);
            $matches = array_filter($groups[$key] ?? [], fn ($existing) => $this->compatibleProvince($record, $existing));
            if ($matches === []) {
                $groups[$key][] = $record;

                continue;
            }
            foreach ($matches as $existing) {
                $same = $this->provinceKey($record['provincia']) === $this->provinceKey($existing['provincia']);
                foreach (['latitud', 'longitud', 'telefono', 'email'] as $field) {
                    $same = $same && $record[$field] === $existing[$field];
                }
                if ($same && count($matches) === 1) {
                    $duplicates++;
                } elseif (count($errors) < self::MAX_ERRORS) {
                    $errors[] = "Filas {$existing['row']} y {$record['row']}: la misma sucursal tiene datos distintos. Corregí el conflicto antes de importar.";
                }
            }
        }
        if ($errors !== []) {
            $this->invalid($errors);
        }

        return [array_merge(...array_values($groups)), $duplicates];
    }

    private function provinceNames(): array
    {
        $names = [];
        if (Schema::hasTable('provincias') && Schema::hasColumn('provincias', 'name')) {
            foreach (DB::table('provincias')->pluck('name') as $name) {
                $names[$this->provinceKey($name)][$this->text($name)] = true;
            }
        }

        return array_map(static fn ($variants) => count($variants) === 1 ? array_key_first($variants) : null, $names);
    }

    private function localityNames(array $provinces): array
    {
        if (! Schema::hasTable('localidads') || ! Schema::hasColumns('localidads', ['name', 'provincia_id'])
            || ! Schema::hasTable('provincias') || ! Schema::hasColumns('provincias', ['id', 'name'])) {
            return [];
        }
        $names = [];
        $rows = DB::table('localidads')
            ->join('provincias', 'provincias.id', '=', 'localidads.provincia_id')
            ->select('provincias.name as province_name', 'localidads.name as locality_name')->get();
        foreach ($rows as $row) {
            $province = $this->provinceKey($row->province_name);
            if ($province !== '' && ($provinces[$province] ?? null) !== null) {
                $names[$province][$this->key($row->locality_name)][$this->text($row->locality_name)] = true;
            }
        }
        foreach ($names as $province => $localities) {
            $names[$province] = array_map(static fn ($variants) => count($variants) === 1 ? array_key_first($variants) : null, $localities);
        }

        return $names;
    }

    private function resolve(array $records, array $snapshot, array $provinces, array $localities, array $confirmedProvinceIds = [], bool $preserveExistingLocality = false): array
    {
        $index = [];
        $locations = [];
        foreach ($snapshot as $row) {
            $record = (array) $row;
            $index[$this->physicalKey($record)][] = $record;
            $locationKey = $this->locationKey($record);
            if ($locationKey !== null) {
                $locations[$locationKey][] = $record;
            }
        }
        $operations = [];
        $matchedIds = [];
        $errors = [];
        foreach ($records as $record) {
            $physicalMatches = $index[$this->physicalKey($record)] ?? [];
            $matches = array_values(array_filter($physicalMatches, fn ($existing) => $this->compatibleProvince($record, $existing)));
            $provinceCorrection = false;
            $confirmedCorrection = null;
            if ($matches === []) {
                // A renamed city or corrected invalid province is accepted only
                // with the same name, address AND exact eight-decimal location.
                // Never choose between candidates based on their active flag.
                $candidates = $locations[$this->locationKey($record)] ?? [];
                if (count($candidates) > 1) {
                    $errors[] = "Fila {$record['row']}: varias fichas comparten nombre, dirección y coordenadas. Revisá la localidad antes de importar.";

                    continue;
                }
                if ($candidates !== []) {
                    $candidate = $candidates[0];
                    $oldKey = $this->provinceKey($candidate['provincia'] ?? '');
                    $newKey = $this->provinceKey($record['provincia']);
                    $provinceCorrection = $oldKey !== '' && ! array_key_exists($oldKey, $provinces)
                        && ($provinces[$newKey] ?? null) !== null;
                    $explicitlyConfirmed = in_array((int) $candidate['id'], $confirmedProvinceIds, true)
                        && $this->physicalKey($candidate) === $this->physicalKey($record)
                        && $oldKey !== $newKey
                        && ($provinces[$oldKey] ?? null) !== null
                        && ($provinces[$newKey] ?? null) !== null;
                    if ($explicitlyConfirmed) {
                        $provinceCorrection = true;
                        $confirmedCorrection = [
                            'row' => $record['row'], 'id' => (int) $candidate['id'],
                            'from' => $candidate['provincia'], 'to' => $provinces[$newKey],
                        ];
                    }
                    if (! $this->compatibleProvince($record, $candidate) && ! $provinceCorrection) {
                        $errors[] = "Fila {$record['row']}: la ubicación existente tiene otra provincia. Revisá esa ficha; no se creó ni sobrescribió una sucursal.";

                        continue;
                    }
                    $matches = [$candidate];
                } else {
                    $unmatchedConfirmation = array_filter($physicalMatches, fn ($existing) => in_array((int) $existing['id'], $confirmedProvinceIds, true));
                    if ($unmatchedConfirmation !== []) {
                        $errors[] = "Fila {$record['row']}: cambiaron las coordenadas de una ficha confirmada. No se autorizó crear otra sucursal.";

                        continue;
                    }
                    $uncertainCorrection = array_filter($physicalMatches, fn ($existing) => $this->provinceKey($existing['provincia'] ?? '') !== ''
                        && ! array_key_exists($this->provinceKey($existing['provincia'] ?? ''), $provinces)
                        && ($provinces[$this->provinceKey($record['provincia'])] ?? null) !== null);
                    if ($uncertainCorrection !== []) {
                        $errors[] = "Fila {$record['row']}: cambiaron provincia y coordenadas de una ficha coincidente. Revisá la ubicación; no se creó ni modificó una sucursal.";

                        continue;
                    }
                }
            }
            if (count($matches) > 1) {
                $errors[] = "Fila {$record['row']}: hay varias sucursales coincidentes en la base. No se eligió ni fusionó ninguna.";

                continue;
            }
            $province = $provinces[$this->provinceKey($record['provincia'])] ?? $record['provincia'];
            if ($matches === []) {
                $values = array_diff_key($record, ['row' => true]);
                $values['provincia'] = $province;
                $values['localidad'] = $localities[$this->provinceKey($province)][$this->key($record['localidad'])] ?? $record['localidad'];
                $values['telefono'] = $record['telefono'] === '' ? null : $record['telefono'];
                $values['email'] = $record['email'] === '' ? null : $record['email'];
                $values['activo'] = true;
                $operations[] = ['state' => 'created', 'values' => $values];

                continue;
            }
            $existing = $matches[0];
            if (isset($matchedIds[$existing['id']])) {
                $errors[] = "Filas {$matchedIds[$existing['id']]} y {$record['row']}: ambas coinciden con un único registro existente pero difieren entre sí. Revisá la provincia y los datos de la sucursal.";

                continue;
            }
            $matchedIds[$existing['id']] = $record['row'];
            $values = [];
            foreach (['latitud', 'longitud'] as $field) {
                $current = $existing[$field] ?? null;
                $current = is_numeric($current) ? number_format(round((float) $current, 8), 8, '.', '') : null;
                if ($record[$field] !== $current) {
                    $values[$field] = $record[$field];
                }
            }
            foreach (['telefono', 'email'] as $field) {
                if ($record[$field] !== '' && $record[$field] !== ($existing[$field] ?? null)) {
                    $values[$field] = $record[$field];
                }
            }
            $existingProvince = $this->text($existing['provincia'] ?? '');
            $resolvedProvince = $this->key($existingProvince) === '' || $provinceCorrection
                ? $province
                : ($provinces[$this->provinceKey($existingProvince)] ?? $existingProvince);
            if ($resolvedProvince !== '' && $resolvedProvince !== ($existing['provincia'] ?? '')) {
                $values['provincia'] = $resolvedProvince;
            }
            $cityChanged = $this->physicalKey($record) !== $this->physicalKey($existing);
            $city = $cityChanged ? $record['localidad'] : $existing['localidad'];
            // A province-only confirmation must not also normalize the city's
            // spelling from its new province's catalogue. Explicit city changes
            // remain visible so the scope guard can reject them.
            $locality = null;
            if (! $preserveExistingLocality || $cityChanged) {
                $locality = $localities[$this->provinceKey($resolvedProvince)][$this->key($city)] ?? ($cityChanged ? $city : null);
            }
            if ($locality !== null && $locality !== $existing['localidad']) {
                $values['localidad'] = $locality;
            }
            $operations[] = ['state' => $values === [] ? 'unchanged' : 'updated', 'id' => $existing['id'], 'values' => $values, 'province_correction' => $confirmedCorrection];
        }
        foreach ($confirmedProvinceIds as $confirmedId) {
            if (! isset($matchedIds[$confirmedId])) {
                $errors[] = "ID {$confirmedId}: la ficha confirmada no tiene una coincidencia única en el Excel. No se guardaron cambios.";
            }
        }
        if ($errors !== []) {
            $this->invalid(array_slice($errors, 0, self::MAX_ERRORS));
        }

        return $operations;
    }

    private function backup(array $snapshot): string
    {
        try {
            $root = realpath(storage_path());
            if ($root === false) {
                throw new \RuntimeException('Storage unavailable');
            }
            $directory = $root.'/app/private/puntos-venta-backups';
            foreach ([config('filesystems.disks.public.root'), public_path(), dirname(base_path()).'/public_html', dirname(base_path()).'/www'] as $published) {
                $published = is_string($published) ? realpath($published) : false;
                if ($published !== false && ($directory === $published || str_starts_with($directory, $published.'/'))) {
                    throw new \RuntimeException('Published backup path');
                }
            }
            $current = $root;
            foreach (['app', 'private', 'puntos-venta-backups'] as $part) {
                $current .= '/'.$part;
                if (is_link($current) || (! is_dir($current) && ! mkdir($current, 0700))) {
                    throw new \RuntimeException('Unsafe backup directory');
                }
            }
            if ((fileperms($directory) & 0077) !== 0) {
                throw new \RuntimeException('Unsafe backup permissions');
            }
            $json = json_encode(['recorded_at_utc' => gmdate('c'), 'table' => 'punto_ventas', 'rows' => $snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
            $path = $directory.'/punto-ventas-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.json';
            $oldMask = umask(0077);
            try {
                $handle = fopen($path, 'x');
                if ($handle === false) {
                    throw new \RuntimeException('Backup unavailable');
                }
                try {
                    if (! chmod($path, 0600) || fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                        throw new \RuntimeException('Incomplete backup');
                    }
                } finally {
                    fclose($handle);
                }
            } finally {
                umask($oldMask);
            }

            return $path;
        } catch (Throwable) {
            $this->invalid(['No se pudo crear un respaldo privado completo de los puntos de venta. No se aplicó la importación; revisá permisos y espacio del servidor.']);
        }
    }

    private function invalid(array $errors): never
    {
        throw ValidationException::withMessages(['archivo' => array_slice($errors, 0, self::MAX_ERRORS)]);
    }
}
