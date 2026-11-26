<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SignInPageTest extends TestCase
{
    public function test_home_shows_the_sign_in_page(): void
    {
        $this->withoutVite()
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/SignIn'));
    }
}
