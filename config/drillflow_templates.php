<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Perfil de plantilla por defecto para boletas de turno en DrillFlow
    |--------------------------------------------------------------------------
    | En Fase 2 cada contratista podrá definir su propio perfil o override JSON
    | (logo, rutas de plantilla .xlsx en S3/Object Storage o reacomodo de celdas)
    | heredando del perfil "generic".
    */
    'default' => 'generic',

    'client_name' => env('DRILLFLOW_EXCEL_CLIENT_NAME', 'TorexGold'),

    'profiles' => [
        'generic' => [
            // Rutas candidatas para el archivo .xlsx base (resources está versionado en Git para Laravel Cloud)
            'template_paths' => [
                resource_path('templates/drillflow/TemplateReporteDiario.xlsx'),
                storage_path('app/templates/TemplateReporteDiario.xlsx'),
            ],

            // En la plantilla genérica se remueve el logo de muestra (CANMEX) para mostrar solo el nombre del contratista
            'remove_existing_drawings' => true,

            // Colores de relleno (ARGB) a limpiar (sin relleno) para quitar resaltados de captura en el template base
            'clear_fill_colors' => ['FFFFFF00'],

            // Nombre exacto de las hojas dentro del libro
            'sheets' => [
                'DIA' => 'DIA',
                'NOCHE' => 'NOCHE',
            ],

            // Coordenadas de campos simples del encabezado y pie
            'scalars' => [
                'company_title' => 'A1',
                'client' => 'D5',
                'report_date' => 'V5',
                'proyecto' => 'D6',
                'planilla' => 'V6',
                'machine' => 'D7',
                'dip' => 'K7',
                'azimuth' => 'O7',
                'shift' => 'V7',
                'flowmeter_start_gal' => 'J16',
                'flowmeter_end_gal' => 'P16',
                // V16, J18, P18, V18 conservan sus fórmulas nativas del Excel
                'comments' => 'A30',
                'diesel_liters' => 'F49',
                'signature_driller' => 'D55',
                'signature_supervisor' => 'N55',
                'signature_client' => 'S55',
            ],

            // Tabla de corridas de perforación (filas 9..12)
            'drilling_runs' => [
                'start_row' => 9,
                'max_rows' => 4,
                'columns' => [
                    'type' => 'A',
                    'diameter' => 'E',
                    'from_depth' => 'G',
                    'to_depth' => 'I',
                    'advance' => 'K',
                    'hole_name' => 'N',
                    'condition' => 'R',
                ],
            ],

            // Tabla de casing instalado (filas 15..18)
            'casings' => [
                'start_row' => 15,
                'max_rows' => 4,
                'columns' => [
                    'diameter' => 'A',
                    'from_depth' => 'C',
                    'to_depth' => 'E',
                    'total_length' => 'G',
                ],
            ],

            // Matriz de Horas de Actividad (Z28 conserva la fórmula =SUM(...))
            // Claves normalizadas como "{category}:{nombre_normalizado}"
            'activities' => [
                // Columna 1 — Perforación (E21:E28)
                'perforacion:pq / hq / nq2 (perforacion)' => 'E21',
                'perforacion:acondicionar' => 'E22',
                'perforacion:rimando' => 'E23',
                'perforacion:perdida de agua' => 'E24',
                'perforacion:entro / salio casing' => 'E25',
                'perforacion:reducir' => 'E26',
                'perforacion:survey / gyro' => 'E27',
                'perforacion:entro / salio tubos' => 'E28',

                // Columna 2 — Instalación de Cuñas (L21:L28)
                'cunas:instalar tapon fierro' => 'L21',
                'cunas:instalar tapon madera' => 'L22',
                'cunas:instalar / sacar cuna' => 'L23',
                'cunas:orientacion cuna' => 'L24',
                'cunas:entro / salio trompo' => 'L25',
                'cunas:perforacion trompo' => 'L26',
                "cunas:entro / salio 5' barril" => 'L27',
                "cunas:entro / salio 10' barril" => 'L28',

                // Columna 3 — Perforación Direccional (S21:S28)
                'direccional:instalar dcb' => 'S21',
                'direccional:sacar dcb' => 'S22',
                'direccional:perforacion con dcb' => 'S23',
                'direccional:prueba packer' => 'S24',
                'direccional:gyro spt' => 'S25',
                'direccional:orientacion de dcb' => 'S26',
                'direccional:perdida de agua / bombeando agua' => 'S27',
                "direccional:entro / salio 5'/10' cb" => 'S28',

                // Columna 4 — Generales y Tiempos (Z21:Z27; Z28 = SUM)
                'generales:platicas de seguridad' => 'Z21',
                'generales:standby / espera liberacion' => 'Z22',
                'generales:mtto / reparacion' => 'Z23',
                'generales:mover / instalar equipo' => 'Z24',
                'generales:axis / true core' => 'Z25',
                'generales:lunch' => 'Z26',
                'generales:viaje' => 'Z27',
            ],

            // Equipo de perforación (filas 38..42)
            'crew' => [
                'supervisor' => ['name' => 'C38', 'hours' => 'O38'],
                'perforista' => ['name' => 'C39', 'hours' => 'O39'],
                'ayudantes' => [
                    ['name' => 'C40', 'hours' => 'O40'],
                    ['name' => 'C41', 'hours' => 'O41'],
                    ['name' => 'C42', 'hours' => 'O42'],
                ],
            ],

            // Gyro Surveys y Gyro SPT (filas 38..42)
            'gyro' => [
                'surveys' => ['Q38', 'Q39', 'Q40', 'Q41', 'Q42'],
                'spt' => ['W38', 'W39', 'W40', 'W41', 'W42'],
            ],

            // Consumo de brocas / otra herramienta (filas 45..48)
            'bit_usages' => [
                'start_row' => 45,
                'max_rows' => 4,
                'columns' => [
                    'serial_number' => 'A',
                    'diameter' => 'D',
                    'from_depth' => 'F',
                    'to_depth' => 'H',
                    'total_meters' => 'J',
                    'other_tools' => 'L',
                ],
            ],

            // Aditivos (3 bloques x 3 filas = 9 espacios)
            'additives' => [
                ['product' => 'A52', 'quantity' => 'F52'],
                ['product' => 'A53', 'quantity' => 'F53'],
                ['product' => 'A54', 'quantity' => 'F54'],
                ['product' => 'I52', 'quantity' => 'N52'],
                ['product' => 'I53', 'quantity' => 'N53'],
                ['product' => 'I54', 'quantity' => 'N54'],
                ['product' => 'Q52', 'quantity' => 'Y52'],
                ['product' => 'Q53', 'quantity' => 'Y53'],
                ['product' => 'Q54', 'quantity' => 'Y54'],
            ],
        ],
    ],
];
