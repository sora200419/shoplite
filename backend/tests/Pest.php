<?php

use Tests\TestCase;

/*
| Every Pest test in tests/Feature runs on Laravel's TestCase.
| Tests run on MySQL (database shoplite_test), set in phpunit.xml.
*/

pest()->extend(TestCase::class)
    ->in('Feature');
