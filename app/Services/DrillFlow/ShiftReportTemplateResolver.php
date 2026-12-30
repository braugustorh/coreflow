<?php

declare(strict_types=1);

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\ShiftReport;
use RuntimeException;

class ShiftReportTemplateResolver
{
    /**
     * Resuelve el perfil de plantilla (.xlsx + mapa declarativo de celdas) para el reporte.
     *
     * En Fase 1 utiliza el perfil genérico configurado en config/drillflow_templates.php.
     * En Fase 2 permitirá resolver plantillas/logos propios del Contractor con fallback a "generic".
     *
     * @return array{
     *     profile_key: string,
     *     template_path: string,
     *     map: array<string, mixed>,
     * }
     */
    public function resolve(ShiftReport $report, ?string $profileOverride = null): array
    {
        $defaultProfileKey = (string) config('drillflow_templates.default', 'generic');
        $profileKey = $profileOverride ?: $defaultProfileKey;

        $profiles = (array) config('drillflow_templates.profiles', []);
        $baseProfile = (array) ($profiles[$defaultProfileKey] ?? []);
        $selectedProfile = isset($profiles[$profileKey])
            ? array_replace_recursive($baseProfile, (array) $profiles[$profileKey])
            : $baseProfile;

        if ($selectedProfile === []) {
            throw new RuntimeException("No existe configuración de plantilla DrillFlow para el perfil '{$profileKey}'.");
        }

        $templatePath = $this->resolveTemplatePath((array) ($selectedProfile['template_paths'] ?? []));

        if ($templatePath === null) {
            throw new RuntimeException(
                'No se encontró la plantilla Excel de reporte diario (TemplateReporteDiario.xlsx) en el servidor.',
            );
        }

        return [
            'profile_key' => $profileKey,
            'template_path' => $templatePath,
            'map' => $selectedProfile,
        ];
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private function resolveTemplatePath(array $candidates): ?string
    {
        foreach ($candidates as $path) {
            if (is_string($path) && $this->isPathReadable($path)) {
                $real = realpath($path);

                return $real ?: $path;
            }
        }

        return null;
    }

    private function isPathReadable(string $path): bool
    {
        if (! file_exists($path)) {
            return false;
        }

        if (is_readable($path)) {
            return true;
        }

        $fp = @fopen($path, 'rb');
        if ($fp !== false) {
            fclose($fp);

            return true;
        }

        return false;
    }
}
