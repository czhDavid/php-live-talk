<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'vendor'])
    ->notPath(['config/reference.php'])
;

return (new PhpCsFixer\Config())
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        // allow inline `/** @var ... */` type assertions before return (e.g. public/index.php)
        'phpdoc_to_comment' => ['allow_before_return_statement' => true],
    ])
    ->setRiskyAllowed(true)
    ->setFinder($finder)
;
