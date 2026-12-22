<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Odonto3DService
{
    private string $apiKey;
    private string $baseUrl;
    private string $patientSalt;
    private string $webhookSecret;

    public function __construct()
    {
        $this->apiKey        = config('services.odonto3d.api_key', '');
        $this->baseUrl       = rtrim(config('services.odonto3d.base_url', 'https://app.odonto3d.cl/api/partners/dimage/v1'), '/');
        $this->patientSalt   = config('services.odonto3d.patient_salt', '');
        $this->webhookSecret = config('services.odonto3d.webhook_secret', '');
    }

    /**
     * Envía el informe de una orden a Odonto3D.
     * Retorna el work_id si fue aceptado, null si fue skipeado (menor de 15, sin texto, o clínica sin opt-in).
     */
    public function sendReport(int $orderId): ?string
    {
        $order = DB::table('orders as o')
            ->join('patients as p', 'p.id', '=', 'o.patient_id')
            ->join('clinics as c', 'c.id', '=', 'o.clinic_id')
            ->where('o.id', $orderId)
            ->select('o.id', 'o.patient_id', 'o.respondida', 'o.clinic_id', 'p.dateofbirth', 'c.odonto3d_enabled')
            ->first();

        if (! $order) {
            throw new \RuntimeException("Orden {$orderId} no encontrada.");
        }

        // Solo enviar órdenes de clínicas que hayan activado el modelo 3D
        if (! $order->odonto3d_enabled) {
            Log::info('odonto3d.skip', ['order_id' => $orderId, 'reason' => 'clinic_not_opted_in', 'clinic_id' => $order->clinic_id]);
            DB::table('orders')->where('id', $orderId)->update([
                'odonto3d_status' => 'skipped',
                'updated_at'      => now(),
            ]);
            return null;
        }

        $age = $order->dateofbirth
            ? (int) \Carbon\Carbon::parse($order->dateofbirth)->diffInYears(now())
            : null;

        // Odonto3D solo admite dentición permanente (≥ 15 años) — validación propia de su API
        if ($age !== null && $age < 15) {
            Log::info('odonto3d.skip', ['order_id' => $orderId, 'reason' => 'patient_age_under_15', 'age' => $age]);
            DB::table('orders')->where('id', $orderId)->update([
                'odonto3d_status' => 'skipped',
                'updated_at'      => now(),
            ]);
            return null;
        }

        $reports = $this->buildReports($orderId);

        if (empty($reports)) {
            Log::info('odonto3d.skip', ['order_id' => $orderId, 'reason' => 'no_report_text']);
            DB::table('orders')->where('id', $orderId)->update([
                'odonto3d_status' => 'skipped',
                'updated_at'      => now(),
            ]);
            return null;
        }

        $externalPatientId = $this->externalPatientId((int) $order->patient_id);
        $studyDate         = $order->respondida
            ? \Carbon\Carbon::parse($order->respondida)->toDateString()
            : now()->toDateString();

        $payload = [
            'external_report_id'  => "DIM-{$orderId}",
            'external_patient_id' => $externalPatientId,
            'study_date'          => $studyDate,
            'patient_age'         => $age,
            'reports'             => $reports,
        ];

        // Incluir external_center_id solo cuando Odonto3D confirme que el campo está habilitado en producción
        if (config('services.odonto3d.send_center_id')) {
            $payload['external_center_id'] = (string) $order->clinic_id;
        }

        $response = Http::withToken($this->apiKey)
            ->timeout(30)
            ->post("{$this->baseUrl}/reports", $payload);

        if ($response->status() === 200) {
            // 200 = replay idempotente (mismo contenido, ya procesado) → devolver work_id existente
            $workId = $response->json('work_id');
            Log::info('odonto3d.duplicate', ['order_id' => $orderId, 'work_id' => $workId]);
            DB::table('orders')->where('id', $orderId)->update([
                'odonto3d_work_id' => $workId,
                'odonto3d_status'  => 'processing',
                'updated_at'       => now(),
            ]);
            return $workId;
        }

        if ($response->status() === 409) {
            // 409 = idempotency_conflict: mismo external_report_id con contenido distinto
            // → el radiólogo enmendó el informe después del primer envío → reenviar con ID versionado
            $versionedId = "DIM-{$orderId}-v" . now()->timestamp;
            Log::warning('odonto3d.conflict_resend', ['order_id' => $orderId, 'versioned_id' => $versionedId]);
            $payload['external_report_id'] = $versionedId;
            $response = Http::withToken($this->apiKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/reports", $payload);
        }

        if (! $response->successful()) {
            throw new \RuntimeException(
                "Odonto3D respondió {$response->status()} para orden {$orderId}: {$response->body()}"
            );
        }

        $workId = $response->json('work_id');

        DB::table('orders')->where('id', $orderId)->update([
            'odonto3d_work_id' => $workId,
            'odonto3d_status'  => 'processing',
            'updated_at'       => now(),
        ]);

        Log::info('odonto3d.sent', ['order_id' => $orderId, 'work_id' => $workId]);

        return $workId;
    }

    /**
     * Construye el array reports[] a partir de las respuestas de cada examen.
     */
    private function buildReports(int $orderId): array
    {
        $dienteCols = array_map(
            fn($n) => "a.diente_{$n}",
            ['11','12','13','14','15','16','17','18','21','22','23','24','25','26','27','28',
             '31','32','33','34','35','36','37','38','41','42','43','44','45','46','47','48',
             '51','52','53','54','55','61','62','63','64','65',
             '71','72','73','74','75','81','82','83','84','85']
        );

        $exams = DB::table('examinations as e')
            ->join('examination_order as eo', 'eo.examination_id', '=', 'e.id')
            ->join('kinds as k', 'k.id', '=', 'e.kind_id')
            ->leftJoin('answers as a', 'a.examination_id', '=', 'e.id')
            ->where('eo.order_id', $orderId)
            ->select(array_merge(
                ['e.id', 'k.id as kind_id', 'k.descipcion as tipo', 'e.piezas', 'a.solo_adjunto',
                 'a.campo_1', 'a.campo_2', 'a.campo_3', 'a.campo_4', 'a.campo_5',
                 'a.campo_6', 'a.campo_7', 'a.campo_8', 'a.campo_9'],
                $dienteCols
            ))
            ->get();

        $valid = [];
        foreach ($exams as $exam) {
            if ($exam->solo_adjunto) continue;
            $text = $this->buildReportText($exam);
            if (mb_strlen($text) < 20) continue;
            $valid[] = ['kind_id' => (string) $exam->kind_id, 'text' => $text];
        }

        $kindCount = array_count_values(array_column($valid, 'kind_id'));
        $kindIndex = [];
        $reports   = [];

        foreach ($valid as $item) {
            $kindId             = $item['kind_id'];
            $kindIndex[$kindId] = ($kindIndex[$kindId] ?? 0) + 1;
            $sourceId           = $kindCount[$kindId] > 1
                ? $kindId . '-' . chr(96 + $kindIndex[$kindId])
                : $kindId;

            $reports[] = ['source_id' => $sourceId, 'report_text' => $item['text']];

            if (count($reports) >= 5) break;
        }

        return $reports;
    }

    /** Valor de campo_N, null si vacío. */
    private function c(object $exam, int $n): ?string
    {
        $v = trim((string) ($exam->{"campo_{$n}"} ?? ''));
        return $v !== '' ? $v : null;
    }

    /** Valor de diente_NN, null si vacío. */
    private function d(object $exam, string $num): ?string
    {
        $col = "diente_{$num}";
        $v   = trim((string) ($exam->$col ?? ''));
        return $v !== '' ? $v : null;
    }

    /** Formatea número de diente FDI: "13" → "1.3". */
    private function fdi(string $num): string
    {
        return mb_strlen($num) === 2 ? "{$num[0]}.{$num[1]}" : $num;
    }

    /** Construye líneas de dientes para una lista de números FDI. */
    private function dienteLines(object $exam, array $nums): array
    {
        $lines = [];
        foreach ($nums as $num) {
            if ($v = $this->d($exam, $num)) {
                $lines[] = "Diente {$this->fdi($num)}: {$v}";
            }
        }
        return $lines;
    }

    /** Ensambla una sección con título, campos clave→valor y líneas extra. */
    private function section(string $title, array $fields, array $extraLines = []): string
    {
        $body = [];
        foreach ($fields as $label => $value) {
            if ($value !== null) $body[] = "{$label}: {$value}";
        }
        $body = array_merge($body, $extraLines);
        if (empty($body)) return '';
        return $title . "\n" . implode("\n", $body);
    }

    private function buildReportText(object $exam): string
    {
        $tipo = $exam->tipo ?? '';

        if ((int) $exam->kind_id === 15 || preg_match('/panorám/iu', $tipo)) {
            return $this->buildTextPanoramica($exam);
        }
        if (preg_match('/bite wing bilateral/iu', $tipo)) {
            return $this->buildTextBiteWingBilateral($exam);
        }
        if (preg_match('/bite wing unilateral derecha/iu', $tipo)) {
            return $this->buildTextBiteWingUnilateral($exam, 'Lado Derecho',
                ['13','14','15','16','17','18','43','44','45','46','47','48','53','54','55','83','84','85'],
                2, 3, 4);
        }
        if (preg_match('/bite wing unilateral izquierda/iu', $tipo)) {
            return $this->buildTextBiteWingUnilateral($exam, 'Lado Izquierdo',
                ['23','24','25','26','27','28','33','34','35','36','37','38','63','64','65','73','74','75'],
                2, 3, 4);
        }
        if (preg_match('/retroalveolar/iu', $tipo)) {
            return $this->buildTextRetroalveolar($exam);
        }
        if (preg_match('/cefalom/iu', $tipo)) {
            return $this->buildTextCefalometrico($exam);
        }
        return $this->buildTextEstandar($exam);
    }

    private function buildTextPanoramica(object $exam): string
    {
        $maxilarTeeth  = ['11','12','13','14','15','16','17','18','21','22','23','24','25','26','27','28','51','52','53','54','55','61','62','63','64','65'];
        $mandibulaTeeth = ['31','32','33','34','35','36','37','38','41','42','43','44','45','46','47','48','71','72','73','74','75','81','82','83','84','85'];

        $sMax = $this->section('Maxilar', [
            'Nivel Óseo Marginal'      => $this->c($exam, 2),
            'Cálculo dentario marginal' => $this->c($exam, 3),
            'Dientes Ausentes'          => $this->c($exam, 5),
        ], array_merge(
            $this->dienteLines($exam, $maxilarTeeth),
            $this->c($exam, 8) ? ["Observaciones: " . $this->c($exam, 8)] : []
        ));

        $sMand = $this->section('Mandíbula', [
            'Nivel Óseo Marginal'       => $this->c($exam, 6),
            'Cálculo dentario marginal'  => $this->c($exam, 7),
            'Dientes Ausentes'           => $this->c($exam, 9),
        ], array_merge(
            $this->dienteLines($exam, $mandibulaTeeth),
            $this->c($exam, 4) ? ["Observaciones: " . $this->c($exam, 4)] : []
        ));

        return trim(implode("\n\n", array_filter([$sMax, $sMand])));
    }

    private function buildTextBiteWingBilateral(object $exam): string
    {
        $derechoTeeth   = ['13','14','15','16','17','18','43','44','45','46','47','48','53','54','55','83','84','85'];
        $izquierdoTeeth = ['23','24','25','26','27','28','33','34','35','36','37','38','63','64','65','73','74','75'];

        $sDer = $this->section('Lado Derecho', [
            'Nivel Óseo Marginal'       => $this->c($exam, 2),
            'Cálculo dentario marginal'  => $this->c($exam, 3),
        ], array_merge(
            $this->dienteLines($exam, $derechoTeeth),
            $this->c($exam, 4) ? ["Observaciones: " . $this->c($exam, 4)] : []
        ));

        $sIzq = $this->section('Lado Izquierdo', [
            'Nivel Óseo Marginal'       => $this->c($exam, 5),
            'Cálculo dentario marginal'  => $this->c($exam, 6),
        ], array_merge(
            $this->dienteLines($exam, $izquierdoTeeth),
            $this->c($exam, 7) ? ["Observaciones: " . $this->c($exam, 7)] : []
        ));

        $parts = array_filter([$sDer, $sIzq]);
        if ($obs = $this->c($exam, 1)) $parts[] = "Observaciones generales: {$obs}";
        return trim(implode("\n\n", $parts));
    }

    private function buildTextBiteWingUnilateral(object $exam, string $lado, array $teeth, int $cNom, int $cCalc, int $cObs): string
    {
        $s = $this->section($lado, [
            'Nivel Óseo Marginal'       => $this->c($exam, $cNom),
            'Cálculo dentario marginal'  => $this->c($exam, $cCalc),
        ], array_merge(
            $this->dienteLines($exam, $teeth),
            $this->c($exam, $cObs) ? ["Observaciones: " . $this->c($exam, $cObs)] : []
        ));

        $parts = array_filter([$s]);
        if ($obs = $this->c($exam, 1)) $parts[] = "Observaciones generales: {$obs}";
        return trim(implode("\n\n", $parts));
    }

    private function buildTextRetroalveolar(object $exam): string
    {
        $maxilarNums   = ['11','12','13','14','15','16','17','18','21','22','23','24','25','26','27','28','51','52','53','54','55','61','62','63','64','65'];
        $mandibulaNums = ['31','32','33','34','35','36','37','38','41','42','43','44','45','46','47','48','71','72','73','74','75','81','82','83','84','85'];

        // Filtrar solo piezas seleccionadas si hay datos en e.piezas
        $piezas = array_filter(array_map('trim', explode(',', $exam->piezas ?? '')));
        if (!empty($piezas)) {
            $maxilarNums   = array_intersect($piezas, $maxilarNums);
            $mandibulaNums = array_intersect($piezas, $mandibulaNums);
        }

        $sMax = $this->section('Maxilar', [
            'Nivel Óseo Marginal'       => $this->c($exam, 2),
            'Cálculo dentario marginal'  => $this->c($exam, 3),
        ], array_merge(
            $this->dienteLines($exam, $maxilarNums),
            $this->c($exam, 4) ? ["Observaciones: " . $this->c($exam, 4)] : []
        ));

        $sMand = $this->section('Mandíbula', [
            'Nivel Óseo Marginal'       => $this->c($exam, 5),
            'Cálculo dentario marginal'  => $this->c($exam, 6),
        ], array_merge(
            $this->dienteLines($exam, $mandibulaNums),
            $this->c($exam, 7) ? ["Observaciones: " . $this->c($exam, 7)] : []
        ));

        $parts = array_filter([$sMax, $sMand]);
        if ($obs = $this->c($exam, 1)) $parts[] = "Observaciones generales: {$obs}";
        return trim(implode("\n\n", $parts));
    }

    private function buildTextCefalometrico(object $exam): string
    {
        $labels = [
            1 => 'Examen radiográfico',
            2 => 'Informe Radiográfico',
            3 => 'Observaciones',
            4 => 'Análisis Rickets',
            5 => 'Análisis Roth',
            6 => 'Análisis Jaraback',
            7 => 'Análisis Steiner',
            8 => 'Análisis Mcnamara',
            9 => 'Otros',
        ];
        $lines = [];
        foreach ($labels as $n => $label) {
            if ($v = $this->c($exam, $n)) $lines[] = "{$label}: {$v}";
        }
        return implode("\n", $lines);
    }

    private function buildTextEstandar(object $exam): string
    {
        $labels = [1 => 'Examen', 2 => 'Informe', 3 => 'Impresión Diagnóstica',
                   4 => 'Observaciones', 5 => 'Hallazgos', 6 => 'Conclusión',
                   7 => 'Nota', 8 => 'Antecedentes', 9 => 'Recomendaciones'];
        $lines = [];
        foreach ($labels as $n => $label) {
            if ($v = $this->c($exam, $n)) $lines[] = "{$label}: {$v}";
        }
        return implode("\n", $lines);
    }

    /**
     * Genera el external_patient_id opaco (sin RUT ni nombre).
     */
    public function externalPatientId(int $patientId): string
    {
        return hash('sha256', $this->patientSalt . $patientId);
    }

    /**
     * Verifica la firma HMAC-SHA256 del webhook de Odonto3D.
     * Cabecera: X-Odonto3D-Signature: t=<unix>,v1=<hex>
     */
    public function verifyWebhookSignature(string $rawBody, string $signatureHeader): bool
    {
        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) === 2) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }

        if (empty($parts['t']) || empty($parts['v1'])) return false;

        $expected = hash_hmac('sha256', $parts['t'] . '.' . $rawBody, $this->webhookSecret);

        return hash_equals($expected, $parts['v1']);
    }

    /**
     * Elimina los datos del paciente en Odonto3D (RGPD/derecho al olvido).
     */
    public function deletePatientData(int $patientId): void
    {
        $externalId = $this->externalPatientId($patientId);
        Http::withToken($this->apiKey)
            ->timeout(15)
            ->delete("{$this->baseUrl}/patients/{$externalId}");
    }

    /**
     * Elimina un informe en Odonto3D por su work_id.
     */
    public function deleteReport(string $workId): void
    {
        Http::withToken($this->apiKey)
            ->timeout(15)
            ->delete("{$this->baseUrl}/reports/{$workId}");
    }
}
