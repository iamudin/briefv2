<?php

test('halaman utama mengarah ke beranda / login', function () {
    $this->get(route('home'))->assertRedirect('/beranda');
    $this->get('/beranda')->assertRedirect(route('login'));
});
