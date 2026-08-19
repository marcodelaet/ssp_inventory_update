<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\PlanningCodeResolver;

$resolver = new PlanningCodeResolver();

$cases = [
    'onsign' => [
        ['player_name' => '0001-GUA-T01'],
        ['player_name' => '0001-GUA-T02'],
        ['player_name' => '0001-GUA-LED'],
        ['player_name' => '0001-GUA-GDF'],
        ['player_name' => '0001-GUA-RUA'],
    ],
    'invian_assai' => [
        ['network' => 'Assaí', 'unit_code' => '234-ASSAí-TAPIOQUEIRAS-AÉREOS', 'face' => 'Aéreo'],
        ['network' => 'Assaí', 'unit_code' => '234-ASSAí-TAPIOQUEIRAS-PÓRTICO', 'face' => 'Pórtico'],
    ],
    'invian_casasbahia' => [
        ['network' => 'Casas Bahia', 'unit_code' => '173 Ponto Frio Barbacena 3 - Mg', 'face' => ''],
        ['network' => 'Via Varejo', 'unit_code' => '1862 - Via Varejo - Shopping Teresina - Pi', 'face' => ''],
    ],
    'invian_cencosud' => [
        ['network' => 'Cencosud', 'unit_code' => 'G02 Cencosud Giga Tamboré 384x720 Corredores', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'B708 - Prezunic Engenheiro Novo | Atendimento', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'PZ615 - Prezunic GO Goiânia Shopping Pórtico', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'P743 - Prezunic Vila Isabel', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'B031 - Gbarbosa BA - Hiper Iguatemi', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'B656 - Bretas (GO) - Campinas São José', 'face' => ''],
        ['network' => 'Cencosud', 'unit_code' => 'G12-Giga Atacado - Nações Unidas (Testeira)', 'face' => ''],
    ],
];

echo "=== OnSign → Planning ===\n";
foreach ($cases['onsign'] as $row) {
    $codes = $resolver->resolveFromOnsign($row);
    echo "{$row['player_name']} => " . implode(', ', $codes) . "\n";
}

echo "\n=== Invian Assaí ===\n";
foreach ($cases['invian_assai'] as $row) {
    $codes = $resolver->resolveFromInvian($row);
    echo "{$row['unit_code']} | {$row['face']} => " . implode(', ', $codes) . "\n";
}

echo "\n=== Invian Casas Bahia / Ponto Frio ===\n";
foreach ($cases['invian_casasbahia'] as $row) {
    $codes = $resolver->resolveFromInvian($row);
    echo "{$row['unit_code']} => " . implode(', ', $codes) . "\n";
}

echo "\n=== Invian Cencosud ===\n";
foreach ($cases['invian_cencosud'] as $row) {
    $codes = $resolver->resolveFromInvian($row);
    echo "{$row['unit_code']} => " . implode(', ', $codes) . "\n";
}

$unitKeyCases = [
    ['network' => 'Assaí', 'unit_code' => '318-ASSAÍ-FORTALEZA-JOQUEI-CLUBE-AÉREOS', 'face' => 'Aéreo'],
    ['network' => 'Assaí', 'unit_code' => '318-ASSAÍ-FORTALEZA-JOQUEI-CLUBE-PÓRTICO', 'face' => 'Pórtico'],
    ['network' => 'Assaí', 'unit_code' => '318-ASSAÍ-FORTALEZA-JOQUEI-CLUBE-CORREDOR', 'face' => 'Corredor'],
    ['network' => 'Assaí', 'unit_code' => '143-ASSAÍ-LAURO-DE-FREITAS-PÓRTICO', 'face' => 'Pórtico'],
    ['network' => 'Casas Bahia', 'unit_code' => '3000 - VM INTERNA', 'face' => 'VM Interna'],
    ['network' => 'Casas Bahia', 'unit_code' => '3000 - COLCHÕES', 'face' => 'Colchões'],
];

echo "\n=== Invian unit keys (propagação de endereço) ===\n";
foreach ($unitKeyCases as $row) {
    $key = $resolver->extractInvianUnitKey($row);
    echo "{$row['unit_code']} => {$key}\n";
}
