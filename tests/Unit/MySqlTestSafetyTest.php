<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Unit;

use RuntimeException;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class MySqlTestSafetyTest extends TestCase
{
    public function test_it_accepts_a_new_isolated_mysql_test_database_name(): void
    {
        MySqlTestSafety::assertSafeDatabaseName('cefam_mysql_test_20270101_010203_0123456789');
        $this->addToAssertionCount(1);
    }

    public function test_it_rejects_shared_phase_and_production_database_names(): void
    {
        foreach (['shared_testing_database', 'phase_specific_test', 'production'] as $name) {
            $rejected = false;
            try {
                MySqlTestSafety::assertSafeDatabaseName($name);
            } catch (RuntimeException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, "Expected {$name} to be refused.");
        }
    }
}
