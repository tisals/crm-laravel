<?php

/*
|--------------------------------------------------------------------------
| Decreto 768/2022 — Tabla de Clasificación de Actividades Económicas
|--------------------------------------------------------------------------
|
| The canonical source of the risk matrix is `database/csv/decreto_768.csv`
| (1,104 rows extracted from the official "Anexo técnico" table of Decreto
| 768 de 2022 — "Por el cual se actualiza la Tabla de Clasificación de
| Actividades Económicas para el Sistema General de Riesgos Laborales").
|
| The payload is NOT materialised here: deriving it at config time costs
| ~1.3 MB of memory on every request boot, and the lookup only runs on the
| enrichment path. `App\Empresas\Infrastructure\Decreto\Decreto768Matrix`
| reads the CSV lazily and memoises it per process.
|
| The matrix carries two structures:
|   entries       4-digit CIIU → the risk class, for the 364 CIIU codes whose
|                 activities ALL carry the same class (493 distinct codes).
|   alternativas  4-digit CIIU → the normative rows for the 129 codes that
|                 carry MORE THAN ONE risk class. The Decreto itself resolves
|                 those by the description of the activity ("Anexo técnico",
|                 literal B.3: "Para determinar el código adicional de la tercera
|                 columna de la tabla, se tendrá en cuenta la descripción de
|                 actividad económica final descrita en la cuarta columna").
|
| NOTHING is inferred. The Decreto assigns a risk class per ACTIVITY, so a
| CIIU that the table does not list has no class and the lookup returns null.
|
| The risk class is stored as the Roman numeral used by the Decreto (I..V).
| `sector_economico` is deliberately absent: the Decreto 768/2022 does not
| carry an economic-sector column (that concept belongs to the CIIU section
| letter, and is resolved by the caller in PR5).
|
*/

return [
    'csv_path' => __DIR__ . '/../database/csv/decreto_768.csv',
];
