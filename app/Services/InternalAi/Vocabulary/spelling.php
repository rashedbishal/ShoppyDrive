<?php

declare(strict_types=1);

/*
 * Spelling variants of high-frequency Banglish function words, mapped to the
 * one spelling the engine's patterns know. Only words that are not also
 * ordinary English words are listed ("ase" is never "as", "dam" is not "dam").
 */
return [
    [
        'id' => 'spelling.koto', 'canonical' => 'koto',
        'bl' => ['koto', 'kotu', 'kuto', 'quoto', 'kotow'],
        'typo' => ['kotooo', 'kotoo', 'kottoo', 'kotooh'],
    ],
    [
        'id' => 'spelling.ache', 'canonical' => 'ache',
        'bl' => ['achhe', 'acche', 'ashe', 'asey', 'achey', 'achee', 'aache', 'acchhe', 'ase'],
        'typo' => ['achhe', 'aschhe', 'aschee', 'asche'],
    ],
    [
        'id' => 'spelling.chai', 'canonical' => 'want',
        'bl' => ['chaye', 'chaay', 'caai', 'cay', 'chaiii', 'chaitesi', 'caitesi', 'chacci', 'cacchi', 'chaichi', 'caichi', 'chaitechi', 'caitechi'],
        'typo' => ['chaii', 'chaiiii', 'chaay', 'chaaai', 'chaaaai'],
    ],
    [
        'id' => 'spelling.dekhao', 'canonical' => 'show',
        'bl' => ['dekhaw', 'dekhaoo', 'dekhawo', 'dekao', 'dekaw', 'dekhaao', 'dkhao', 'dakhao', 'dikhao', 'dekhaiyen', 'dekhaiben', 'dekhaan'],
        'typo' => ['dekhaoooo', 'dekhawwww', 'dekhaaaao', 'dekhaoo'],
    ],
    [
        'id' => 'spelling.valo', 'canonical' => 'good',
        'bl' => ['valo', 'vlo', 'bhalo', 'bhlo', 'vallo', 'bhallo', 'balo', 'vhalo', 'valoo', 'bhaalo', 'vaalo', 'bhalooo'],
        'typo' => ['valooo', 'valoo', 'vlooo', 'bhaloo'],
    ],
    [
        'id' => 'spelling.dam', 'canonical' => 'price',
        'bl' => ['daam', 'dham', 'daamm', 'dammm', 'daaam', 'dame', 'daamer', 'dhamer'],
        'typo' => ['dammmm', 'daamm', 'daaaam'],
    ],
    [
        'id' => 'spelling.ghori', 'canonical' => 'watch',
        'bl' => ['ghori', 'ghoree', 'ghorii', 'ghorie', 'ghory', 'gori', 'ghoori', 'ghorry', 'ghorri', 'ghorita', 'ghoritar', 'ghorigulo', 'ghorir', 'ghorite'],
        'typo' => ['ghoriii', 'ghorii', 'gorii', 'ghoriee'],
    ],
    [
        'id' => 'spelling.kom', 'canonical' => 'cheap',
        'bl' => ['komdami', 'komdame', 'komdamer', 'kom dami', 'kom dame', 'kom damer'],
        'typo' => ['kom dammi', 'kom damee', 'komdammi'],
    ],
];
