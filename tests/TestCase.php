<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.


namespace Tests;

use App\Models\Usuario;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function actingAs(UserContract $user, $guard = null)
    {
        parent::actingAs($user, $guard);
        if ($user instanceof Usuario) {
            $this->withSession(['auth_session_version' => (int) $user->auth_session_version]);
        }

        return $this;
    }

    protected function getFollowingPaginationRedirects(string $uri, array $headers = [])
    {
        $this->followRedirects = true;

        try {
            return $this->get($uri, $headers);
        } finally {
            $this->followRedirects = false;
        }
    }
}
