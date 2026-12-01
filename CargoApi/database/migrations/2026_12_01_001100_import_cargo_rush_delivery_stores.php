<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const STORES = [
        4804 => 'IMPASUG,ONG',
        4813 => 'DAMILAG HIGHWAY',
        6593 => 'ALAE HIGHWAY',
        6617 => 'MANOLO COLLEGE',
        4355 => 'KISOLON SUMILAO',
        4961 => 'LIBONA',
        2749 => 'ALAE CENTRO',
        6238 => 'DICLUM HIGHWAY',
        6394 => 'DALIRIG CENTRO',
        6537 => 'DAMILAG CENTRO',
        4149 => 'GUSA JUNCTION',
        4763 => 'CPI GUSA 2',
        2590 => 'BARRA JOHNDORF',
        5756 => 'COMBRIGDE IPONAN',
        2987 => 'OPOL GENABE',
        2455 => 'AGORA TERMINAL',
        3782 => 'MESA VERTE',
        4245 => 'AVIDA CENTRIO',
        5775 => 'LIMKETKAI LAPASAN',
        2423 => 'CAPTAIN VICENTE',
        2618 => 'LIFESTYLE CDO',
        6380 => 'ULIO PACANA CDO',
        3704 => 'BACOLOD CENTRO',
        4023 => 'KAUSWAGAN LDN',
        3318 => 'LINAMON CENTRO',
        2502 => 'MSU IIT',
        5789 => 'ILIGAN HIGHWAY',
        4305 => 'BALO-I',
        2812 => 'TOMINOBO ILIGAN',
        3811 => 'INITAO HIGHWAY',
        5591 => 'INITAO TUBIGAN',
        4272 => 'LAGUINDINGAN HIGHWAY',
        3336 => 'ALUBIJID',
        3430 => 'MANTICAO',
        2785 => 'PETRON TIBANGA',
        3389 => 'KIWALAN CENTRO',
        5392 => 'STA. FILOMENA ILIGAN',
        3236 => 'PETRON LUGAIT',
        2828 => 'NAAWAN',
        4985 => 'ELSALVADOR CROSSING',
        6323 => 'LUGAIT HIGHWAY',
        6599 => 'MANTICAO HIGHWAY',
        5901 => 'GINGOOG GUANZON',
        5083 => 'TALISAYAN POBLACION',
        4393 => 'LAGONGLONG CENTRO',
        4718 => 'BALINGASAG CENTRO',
        3341 => 'JASAAN CENTRO',
        4761 => 'BALINGOAN TERMINAL',
        3122 => 'SALAY',
        4962 => 'SUGBONGCOGON',
        5377 => 'BURUUN ILIGAN CITY',
        5633 => 'STA ELENA ILIGAN CITY',
        3179 => 'TUBOD ILIGAN',
        5422 => 'TUBOD CENTRO',
        6044 => 'TIPANOY ILIGAN',
        3054 => 'PALAO ILIGAN',
        5697 => 'UBALDO LAYA ILIGAN',
        2619 => 'ILIGAN CITY PLAZA',
        2501 => 'CATHEDRAL ILIGAN',
        4021 => 'ROTONDA ILIGAN',
        5448 => 'LUINAB CENTRO ILIGAN',
        4122 => 'ILIGAN ACMAC',
        5396 => 'DALIPUGA ILIGAN',
        6128 => 'SAN ROQUE ILIGAN',
        4579 => 'MOLUGAN HIGHWAY',
        5411 => 'OPOL HIGHWAY',
        5851 => 'SUN LUIZ GINGOOG',
        3910 => 'GINGOOG PLAZA',
        5815 => 'GINGOOG AVENUE',
        3642 => 'MEDINA',
        6203 => 'GINGOOG VETERANS',
        6215 => 'LIPUNAN HOSPITAL',
        6331 => 'LINGGAGAO BALINGASAG',
        2390 => 'CDO VILLANUEVA',
        5050 => 'TAGOLOAN POBLACION',
        4042 => 'BUGO POBLACION',
        4180 => 'BUGO HIGHWAY',
        4814 => 'GMC TABLON',
        5528 => 'SEAOIL BALOY CDO',
        2063 => 'CUMC',
        5612 => 'CPI PUERTO CAGAYAN',
        5661 => 'VELOX AGUSAN CDO',
        6492 => 'OBLACION MALITBOG',
        5862 => 'STA. ANA TAGOLOAN',
        2434 => 'TAGOLOAN PHOENIX',
        3413 => 'SHELL TALAKAG',
        6401 => 'SAN ISIDRO TALAKAG',
        5587 => 'LUMBIA MADERAZO CDO',
        1988 => 'PETRON XAVIER',
        4380 => 'MARTERZONE',
        5578 => 'BUENAVISTA PATAG CDO',
        5494 => 'NORTHGLOW PUEBLO UPTOWN',
        5734 => 'MASTERSON MILES CDO',
        1862 => 'GRANVIA RESIDENCES',
        6122 => 'CORRALES AVENUE CDO',
        6379 => 'MAANDIG AVENUE',
        4367 => 'ALUBA MACASANDIG',
        2511 => 'GAISANO MACASANDIG',
        1952 => 'VELEZ',
        2840 => 'NAZARETH CDO',
        2061 => 'JR BORJA',
        1882 => 'CDO PLAZA',
        6466 => 'CAMAMAN-AN CDO',
        1755 => 'GEORGETOWN CYBERMALL',
        6284 => 'CARMEN AVENUE',
        6554 => 'BONBON CDO',
        2505 => 'VAMENTA CARMEN',
        1891 => 'COC',
        4867 => 'PUEBLO PN ROA',
        5158 => 'CANITOAN CDO',
        5944 => 'BAYABAS CDO',
        2244 => 'BULUA CANDIDA',
        2858 => 'KAUSWAGAN BONBON',
        5660 => 'NHA KAUSWAGAN CDO',
        2556 => 'PETRON IPONAN',
        9972 => 'CDO KITCHEN',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $companyId = DB::table('companies')->whereNull('deleted_at')
                ->whereIn('code', ['cargo-rush', 'cargorush'])
                ->orderByRaw('case when code = ? then 0 else 1 end', ['cargorush'])
                ->lockForUpdate()->value('id');
            if ($companyId === null) {
                return;
            }

            $now = now();
            $existing = DB::table('delivery_stores')->where('company_id', $companyId)
                ->whereIn('store_number', array_map(strval(...), array_keys(self::STORES)))
                ->get(['id', 'store_number', 'name'])->groupBy('store_number');
            $new = [];

            foreach (self::STORES as $number => $name) {
                if ($existing->has($number)) {
                    $changed = $existing->get($number)->filter(fn ($store) => $store->name !== $name)->pluck('id');
                    if ($changed->isNotEmpty()) {
                        DB::table('delivery_stores')->whereIn('id', $changed)->update(['name' => $name, 'updated_at' => $now]);
                    }

                    continue;
                }

                $new[] = [
                    'id' => strtolower((string) Str::ulid()),
                    'company_id' => $companyId,
                    'store_number' => (string) $number,
                    'name' => $name,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($new, 100) as $rows) {
                DB::table('delivery_stores')->insert($rows);
            }
        }, 3);
    }

    public function down(): void
    {
        // Imported stores may already be linked to trips.
    }
};
