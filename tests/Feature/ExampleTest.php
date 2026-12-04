<?php

it('redirects a guest from the homepage to staff login', function () {
    $this->get('/')->assertRedirect(route('login'));
});
