<?php

it('serves the framework health check', function () {
    $this->get('/up')->assertOk();
});
