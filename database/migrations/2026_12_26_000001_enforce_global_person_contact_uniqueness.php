<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\People\PersonContactValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['usuarios', 'pacientes'];

    public function up(): void
    {
        $this->dropTriggers();
        Schema::dropIfExists('person_contact_claims');

        $claims = $this->existingClaims();

        Schema::create('person_contact_claims', function (Blueprint $table): void {
            $table->string('contact_type', 16);
            $table->string('normalized_value', 254);
            $table->string('rut', 12);
            $table->primary(['contact_type', 'normalized_value'], 'person_contact_claims_primary');
            $table->index('rut', 'person_contact_claims_rut_index');
        });

        foreach ($claims as $claim) {
            DB::table('person_contact_claims')->insertOrIgnore($claim);
        }

        $this->createTriggers();
    }

    public function down(): void
    {
        $this->dropTriggers();
        Schema::dropIfExists('person_contact_claims');
    }

    private function dropTriggers(): void
    {
        foreach (self::TABLES as $table) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$table.'_contacts_after_'.$event);
            }
        }
    }

    private function existingClaims(): array
    {
        $claims = [];

        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->get(['rut', 'email', 'telefono']) as $person) {
                foreach (['email', 'telefono'] as $type) {
                    $value = PersonContactValue::normalize($type, $person->{$type});
                    if ($value === null) {
                        continue;
                    }

                    $key = $type.':'.$value;
                    if (isset($claims[$key]) && $claims[$key]['rut'] !== $person->rut) {
                        throw new RuntimeException(
                            'No se puede activar la unicidad global: hay contactos repetidos entre personas. '
                            .'Corrige los correos o teléfonos duplicados y vuelve a ejecutar las migraciones.'
                        );
                    }

                    $claims[$key] = [
                        'contact_type' => $type,
                        'normalized_value' => $value,
                        'rut' => $person->rut,
                    ];
                }
            }
        }

        return array_values($claims);
    }

    private function createTriggers(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('La unicidad de contactos no está implementada para este motor de base de datos.');
        }

        $eachRow = $driver === 'sqlite' ? '' : ' FOR EACH ROW';

        foreach (self::TABLES as $table) {
            $otherTable = $table === 'usuarios' ? 'pacientes' : 'usuarios';

            $insertSql = $this->insertClaimSql('email', $this->contactExpression('email', 'NEW'))
                .$this->insertClaimSql('telefono', $this->contactExpression('telefono', 'NEW'));

            DB::unprepared(<<<SQL
CREATE TRIGGER `{$table}_contacts_after_insert`
AFTER INSERT ON `{$table}`{$eachRow}
BEGIN
{$insertSql}
END
SQL);

            $updateSql = $this->insertClaimSql('email', $this->contactExpression('email', 'NEW'))
                .$this->insertClaimSql('telefono', $this->contactExpression('telefono', 'NEW'))
                .$this->releaseOldClaimSql(
                    'email',
                    $this->contactExpression('email', 'OLD'),
                    $this->contactExpression('email', 'NEW'),
                    $otherTable
                )
                .$this->releaseOldClaimSql(
                    'telefono',
                    $this->contactExpression('telefono', 'OLD'),
                    $this->contactExpression('telefono', 'NEW'),
                    $otherTable
                );

            DB::unprepared(<<<SQL
CREATE TRIGGER `{$table}_contacts_after_update`
AFTER UPDATE ON `{$table}`{$eachRow}
BEGIN
{$updateSql}
END
SQL);

            $deleteSql = $this->releaseDeletedClaimSql('email', $this->contactExpression('email', 'OLD'), $otherTable)
                .$this->releaseDeletedClaimSql('telefono', $this->contactExpression('telefono', 'OLD'), $otherTable);

            DB::unprepared(<<<SQL
CREATE TRIGGER `{$table}_contacts_after_delete`
AFTER DELETE ON `{$table}`{$eachRow}
BEGIN
{$deleteSql}
END
SQL);
        }
    }

    private function insertClaimSql(string $type, string $valueExpression): string
    {
        $column = $type === 'email' ? 'email' : 'telefono';

        return <<<SQL
INSERT INTO `person_contact_claims` (`contact_type`, `normalized_value`, `rut`)
SELECT '{$type}', {$valueExpression}, NEW.`rut`
WHERE NEW.`{$column}` IS NOT NULL AND TRIM(NEW.`{$column}`) <> ''
AND NOT EXISTS (
    SELECT 1 FROM `person_contact_claims`
    WHERE `contact_type` = '{$type}'
      AND `normalized_value` = {$valueExpression}
      AND `rut` = NEW.`rut`
);
SQL;
    }

    private function releaseOldClaimSql(string $type, string $oldValue, string $newValue, string $otherTable): string
    {
        $column = $type === 'email' ? 'email' : 'telefono';
        $valueChanged = DB::getDriverName() === 'sqlite'
            ? "{$oldValue} IS NOT {$newValue}"
            : "NOT ({$oldValue} <=> {$newValue})";

        return <<<SQL
DELETE FROM `person_contact_claims`
WHERE `contact_type` = '{$type}'
  AND `rut` = OLD.`rut`
  AND `normalized_value` = {$oldValue}
  AND OLD.`{$column}` IS NOT NULL AND TRIM(OLD.`{$column}`) <> ''
  AND {$valueChanged}
  AND NOT EXISTS (
      SELECT 1 FROM `{$otherTable}`
      WHERE `rut` = OLD.`rut` AND {$this->otherValueExpression($type, $otherTable)} = {$oldValue}
  );
SQL;
    }

    private function releaseDeletedClaimSql(string $type, string $oldValue, string $otherTable): string
    {
        $column = $type === 'email' ? 'email' : 'telefono';

        return <<<SQL
DELETE FROM `person_contact_claims`
WHERE `contact_type` = '{$type}'
  AND `rut` = OLD.`rut`
  AND `normalized_value` = {$oldValue}
  AND OLD.`{$column}` IS NOT NULL AND TRIM(OLD.`{$column}`) <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `{$otherTable}`
      WHERE `rut` = OLD.`rut` AND {$this->otherValueExpression($type, $otherTable)} = {$oldValue}
  );
SQL;
    }

    private function otherValueExpression(string $type, string $table): string
    {
        return $type === 'email'
            ? "LOWER(TRIM(`{$table}`.`email`))"
            : $this->phoneExpression("`{$table}`.`telefono`");
    }

    private function contactExpression(string $type, string $row): string
    {
        return $type === 'email'
            ? "LOWER(TRIM({$row}.`email`))"
            : $this->phoneExpression("{$row}.`telefono`");
    }

    private function phoneExpression(string $value): string
    {
        $compact = $value;
        foreach ([32, 9, 10, 13, 45, 46, 40, 41, 43] as $character) {
            $compact = "REPLACE({$compact}, CHAR({$character}), '')";
        }

        return "CASE "
            ."WHEN LENGTH({$compact}) = 11 AND SUBSTR({$compact}, 1, 3) = '569' THEN SUBSTR({$compact}, 4) "
            ."WHEN LENGTH({$compact}) = 9 AND SUBSTR({$compact}, 1, 1) = '9' THEN SUBSTR({$compact}, 2) "
            ."ELSE {$compact} END";
    }
};
