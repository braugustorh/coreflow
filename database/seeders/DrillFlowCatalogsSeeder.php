<?php

namespace Database\Seeders;

use App\Models\DrillFlow\Activity;
use App\Models\DrillFlow\Consumable;
use Illuminate\Database\Seeder;

class DrillFlowCatalogsSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedActivities();
        $this->seedConsumables();
    }

    protected function seedActivities(): void
    {
        $activities = [
            // 1. Perforación
            ['code' => 'DRI', 'name' => 'PQ / HQ / NQ2 (Perforación)', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => true, 'sort' => 10],
            ['code' => 'CON', 'name' => 'Acondicionar', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 20],
            ['code' => 'REA', 'name' => 'Rimando', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 30],
            ['code' => 'RLC', 'name' => 'Pérdida de agua', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 40],
            ['code' => 'IRC', 'name' => 'Entró / Salió Casing', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 50],
            ['code' => 'RED', 'name' => 'Reducir', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 60],
            ['code' => 'SUR', 'name' => 'Survey / Gyro', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 70],
            ['code' => 'IRR', 'name' => 'Entró / Salió Tubos', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 80],
            ['code' => 'RSP', 'name' => 'Cortando / Despegando Tubería', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 90],
            ['code' => 'TRI', 'name' => 'Perforación Tricono', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => true, 'sort' => 100],
            ['code' => 'CEM', 'name' => 'Cementación', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 110],
            ['code' => 'REE', 'name' => 'Re-entrada de Barreno', 'category' => Activity::CATEGORY_PERFORACION, 'counts' => true, 'productive' => false, 'sort' => 120],

            // 2. Instalación de Cuñas
            ['code' => 'WED', 'name' => 'Instalar Tapón Fierro', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 210],
            ['code' => 'WED', 'name' => 'Instalar Tapón Madera', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 220],
            ['code' => 'WED', 'name' => 'Instalar / Sacar Cuña', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 230],
            ['code' => 'WED', 'name' => 'Orientación Cuña', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 240],
            ['code' => 'IRR', 'name' => 'Entró / Salió Trompo', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 250],
            ['code' => 'REA', 'name' => 'Perforación Trompo', 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 260],
            ['code' => 'IRR', 'name' => "Entró / Salió 5' Barril", 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 270],
            ['code' => 'IRR', 'name' => "Entró / Salió 10' Barril", 'category' => Activity::CATEGORY_CUNAS, 'counts' => true, 'productive' => false, 'sort' => 280],

            // 3. Perforación Direccional
            ['code' => 'DCI', 'name' => 'Instalar DCB', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 310],
            ['code' => 'DCI', 'name' => 'Sacar DCB', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 320],
            ['code' => 'DDR', 'name' => 'Perforación con DCB', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => true, 'sort' => 330],
            ['code' => 'REA', 'name' => 'Rimando Curva', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 340],
            ['code' => 'MAI', 'name' => 'Mtto DCB / Cambio Setting', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 350],
            ['code' => 'PAC', 'name' => 'Prueba Packer', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 360],
            ['code' => 'SUR', 'name' => 'Gyro SPT', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 370],
            ['code' => 'DCI', 'name' => 'Orientación de DCB', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 380],
            ['code' => 'RLC', 'name' => 'Pérdida de agua / Bombeando agua', 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 390],
            ['code' => 'IRR', 'name' => "Entró / Salió 5'/10' CB", 'category' => Activity::CATEGORY_DIRECCIONAL, 'counts' => true, 'productive' => false, 'sort' => 400],

            // 4. Generales y Tiempos
            ['code' => 'SAF', 'name' => 'Pláticas de Seguridad', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 510],
            ['code' => 'STB', 'name' => 'Standby / Espera Liberación', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 520],
            ['code' => 'MAI', 'name' => 'Mtto / Reparación', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 530],
            ['code' => 'MOV', 'name' => 'Mover / Instalar Equipo', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 540],
            ['code' => 'TCR', 'name' => 'Axis / True Core', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 550],
            ['code' => 'DEL', 'name' => 'Demoras (Falta Agua / Clima / DCB)', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 560],
            ['code' => 'WTC', 'name' => 'Condiciones Climáticas', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 570],
            ['code' => 'TEL', 'name' => 'Televiewer', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 580],
            ['code' => 'BLT', 'name' => 'Voladura (Blast)', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 590],
            ['code' => 'OTH', 'name' => 'Otros Servicios', 'category' => Activity::CATEGORY_GENERALES, 'counts' => true, 'productive' => false, 'sort' => 600],

            // Informativas fuera del bloque de 12 horas del turno
            ['code' => 'NINGUNO', 'name' => 'Lunch', 'category' => Activity::CATEGORY_GENERALES, 'counts' => false, 'productive' => false, 'sort' => 900],
            ['code' => 'TRA', 'name' => 'Viaje', 'category' => Activity::CATEGORY_GENERALES, 'counts' => false, 'productive' => false, 'sort' => 910],
        ];

        foreach ($activities as $item) {
            Activity::query()->updateOrCreate(
                [
                    'name' => $item['name'],
                    'category' => $item['category'],
                ],
                [
                    'code' => $item['code'],
                    'counts_toward_shift_hours' => $item['counts'],
                    'is_productive' => $item['productive'],
                    'sort_order' => $item['sort'],
                    'is_active' => true,
                ],
            );
        }
    }

    protected function seedConsumables(): void
    {
        // Catálogo oficial extraído de REF_COST_ADDITIVES (DrillingReport.accdb)
        $additives = [
            ['MCST', 'Clay-Star', 'MayanStar', null, '18.9 l', 114.40],
            ['MCSL', 'Clay-Slayer', 'MayanStar', null, '15 kg', null],
            ['MFS', 'Foam-Star Ultra', 'MayanStar', null, '18.9 l', null],
            ['MGB', 'GeoBond', 'MayanStar', 'Polymer', '15 kg', 172.57],
            ['MLSP', 'Lubra-Star Plus', 'MayanStar', 'Lubricant', '18.9 l', 97.00],
            ['MMF', 'Magma Fiber', 'MayanStar', 'Fluid Loss Control', '11.34 kg', 45.00],
            ['MSS', 'Sand-Star', 'MayanStar', 'Polymer', '13.5 kg', 267.00],
            ['MSA', 'Soda Ash', 'MayanStar', null, '25 kg', 31.00],
            ['MSSD', 'Star Seal DHF', 'MayanStar', null, null, 36.75],
            ['MSD2', 'Star-Drill 2000', 'MayanStar', 'Polymer', '18.9 l', 146.62],
            ['MSDR', 'Star-Drill RD', 'MayanStar', 'Polymer', '15 kg', 177.80],
            ['MSDL', 'Star-Drill Liquid', 'MayanStar', 'Polymer', '18.9 l', null],
            ['MSSO', 'Star-Sorb', 'MayanStar', 'Polymer', '22.7 kg', null],
            ['MST', 'Star-Tex', 'MayanStar', null, '22.7 kg', null],
            ['MSP', 'Star-Plex', 'MayanStar', null, '11.34 kg', null],
            ['MSGP', 'Star-Gel Premium', 'MayanStar', 'Bentonite', '22.7 kg', 14.36],
            ['MSGX', 'Star-Gel Xtra', 'MayanStar', 'Bentonite', null, null],
            ['MSP3', 'Star-Plug 3/8"', 'MayanStar', 'Bentonite', '22.7 kg', 29.00],
            ['MSP8', 'Star-Plug 8/20"', 'MayanStar', 'Bentonite', null, null],
            ['MSWS', 'Swell-Star', 'MayanStar', 'Fluid Loss Control', '12.48 kg', 117.70],
            ['MTSL', 'Thin-Star L', 'MayanStar', null, '18.9 l', 90.00],
            ['MTSH', 'Trol-Star HV', 'MayanStar', null, '18.9 l', 108.75],
            ['MTS', 'Tube-Star', 'MayanStar', 'Linseed Soap', '18.9 l', 78.27],
            ['MVRG', 'Viper 501 DRG', 'MayanStar', 'Rod Grease', '17 kg', 95.00],
            ['MWRG', 'Wolverine DRG', 'MayanStar', 'Rod Grease', '17 kg', 105.50],
            ['MLGS', 'Liquid Grease-Star', 'MayanStar', 'Rod Grease', '18.9 l', null],
            ['MTSE', 'Thread Star Eco', 'MayanStar', 'Thread Grease', '18.9 l', null],
            ['MRG', 'Rapid Gel', 'MayanStar', 'Bentonite', '22.7 kg', null],
            ['MSBT', 'Bio-Tack DRG', 'MayanStar', 'Rod Grease', '17 kg', null],
            ['AGEL', 'AMC GEL', 'AMC', 'Bentonite', '22.7 kg', 10.95],
            ['ABP', 'Bentonite Plug 3/8"', 'AMC', 'Bentonite', null, null],
            ['ABS', 'Bore Seal', 'AMC', 'Fluid Loss Control', null, 35.00],
            ['ACW', 'Corewell', 'AMC', null, null, null],
            ['ACR6', 'CR 650', 'AMC', null, '15 kg', 105.00],
            ['AEPL', 'Ezee Pac L', 'AMC', null, '25 kg', 189.50],
            ['AEPR', 'Ezee Pac R', 'AMC', null, '25 kg', 191.05],
            ['AET', 'Ezee Trol', 'AMC', null, null, null],
            ['AMF', 'Magma Fiber', 'AMC', 'Fluid Loss Control', null, null],
            ['APL', 'Plug', 'AMC', null, null, null],
            ['APL16', 'Enviro Plug #16', 'AMC', null, '22.7 kg', 26.68],
            ['AXT', 'Rod Grease Xtra Tacky', 'AMC', 'Rod Grease', '17 kg', 101.55],
            ['ALRG', 'Liquid Rod Grease', 'AMC', 'Rod Grease', null, null],
            ['ASA', 'Soda Ash', 'AMC', null, '22.7 kg', 29.00],
            ['ATL', 'Tube Lube', 'AMC', 'Linseed Soap', '20 kg', 84.00],
            ['A206', 'AMC 206', 'AMC', 'Polymer', null, null],
            ['ABF', 'BOS FIX', 'AMC', 'Fluid Loss Control', null, null],
            ['AHEG', 'Hydro EZ Grout', 'AMC', 'Fluid Loss Control', null, null],
            ['AEB', 'Ezee Bore', 'AMC', null, null, null],
            ['OCB', 'Cement Bags', 'Other', null, 'saco', 16.78],
            ['OBPR', 'Black Plastic Roll', 'Other', null, 'rollo', null],
            ['OFAC', 'Fester Accelerator', 'Other', null, '20 l', null],
            ['OFAT', 'Frac Attack', 'Other', null, null, null],
            ['OEP', 'Enviro Plug Medium', 'Other', 'Bentonite', null, null],
            ['OMG', 'Max Gel', 'KBI', 'Bentonite', null, null],
            ['OAS', 'Aluminum sulfate', 'Other', null, null, null],
            ['ATG', 'Thread Grease', 'AMC', 'Thread Grease', null, null],
            ['CCR', 'Cetco Crumbles', 'Other', 'Bentonite', null, null],
            ['SLP', 'Slurry Pro', 'KBI', null, '25 kg', null],
            ['CSM', 'Core Smart', 'KBI', null, null, null],
            ['DIES', 'Diesel', 'Other', 'Diesel', 'l', null],
        ];

        foreach ($additives as [$code, $name, $brand, $sub, $presentation, $cost]) {
            Consumable::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'brand' => $brand,
                    'category' => $code === 'DIES' ? Consumable::CATEGORY_FUEL : Consumable::CATEGORY_ADDITIVE,
                    'subcategory' => $sub,
                    'presentation' => $presentation,
                    'reference_cost_usd' => $cost,
                    'is_active' => true,
                ],
            );
        }

        // Catálogo oficial extraído de REF_COST_STEEL (DrillingReport.accdb)
        $steels = [
            ['PB', 'PQ Bit', 1595.00],
            ['PR', "PQ Rod (10')", null],
            ['PCB', 'PQ Core barrel with complete Inner barrel Assy', 5750.00],
            ['PC', 'PW Casing (3 m)', 434.50],
            ['PCS', 'PW Casing shoes', 561.00],
            ['PT', 'PW / PQ tricone', 1485.00],
            ['HB', 'HQ Bit', 819.50],
            ['HR', "HQ Rod (10')", 253.00],
            ['HCB', 'HQ Core barrel with complete Inner barrel Assy', 4936.00],
            ['HC', "HW Casing (10')", 341.00],
            ['HCS', 'HW Casing shoe', 352.00],
            ['HRS', 'HQ Rod shoe', 375.00],
            ['HT', 'HQ Tricone bit', 1072.50],
            ['NB', 'NQ Bit', 478.50],
            ['NR', "NQ Rod (10')", null],
            ['NCB', 'NQ Core barrel with complete Inner barrel Assy', 3635.00],
            ['NT', 'NQ Tricone bit', 795.00],
            ['NHB', 'NQ Hexagonal Barrel 10ft', null],
            ['NOR', 'NQ oversize reamer Fordia', null],
            ['NOB', 'NQ Bit oversize Fordia', null],
            ['WWP', 'Window Wedge PQ', 5135.00],
            ['WWH', 'Window Wedge HQ', 4799.96],
            ['BWH', 'Bypass Wedge HQ', 2459.60],
            ['BWN', 'Bypass Wedge NQ', 2287.60],
            ['PWA', 'PQ wedge anchor', 418.00],
            ['HWA', 'HQ wedge anchor', 350.00],
            ['TBH', 'Tapered HQ bit', 410.85],
            ['TBN', 'Tapered NQ bit', 278.50],
            ['SB', 'Steel Basket', null],
            ['SP', 'Steel Plug / Metal Hole Plug', null],
            ['WP', 'Wood Plug', null],
            ['PUM', 'Supply Pump', null],
            ['HLC', 'HQ Locking Coupling', null],
            ['HRE', 'HQ Reamer', null],
            ['CCL', 'Casing Cutter Lugs', null],
        ];

        foreach ($steels as [$code, $name, $cost]) {
            Consumable::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'brand' => null,
                    'category' => Consumable::CATEGORY_STEEL,
                    'subcategory' => 'Steel / Tooling',
                    'presentation' => 'pza',
                    'reference_cost_usd' => $cost,
                    'is_active' => true,
                ],
            );
        }
    }
}
