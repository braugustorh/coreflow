@php
    $previewSacks    = $previewSacks ?? [];
    $overweightSacks = $overweightSacks ?? [];
    $summary         = $summary ?? [];
    $maxWeight       = (float) ($maxWeight ?? 25.0);
    $totalWeight     = (float) ($totalWeight ?? 0.0);
    $totalSamples    = (int) ($totalSamples ?? 0);
    $totalSacks      = (int) ($totalSacks ?? count($previewSacks));
    $layoutSource    = $layoutSource ?? 'automatic';
    $importedByName  = $importedByName ?? null;
    $importedAt      = $importedAt ?? null;
    $hasStaleImport  = (bool) ($hasStaleImport ?? false);
    $hasError        = !empty($error) || empty($previewSacks);
    $blocks          = array_chunk($previewSacks, 5);
@endphp

<div class="sp-root">
    @if($hasError)
        <div class="sp-empty" role="status">
            <div class="sp-empty-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/>
                    <path d="m3.3 7 8.7 5 8.7-5"/>
                    <path d="M12 22V12"/>
                </svg>
            </div>
            <h3 class="sp-empty-title">Sin vista previa disponible</h3>
            <p class="sp-empty-text">
                {{ $error ?? 'Esta Work Order aún no tiene muestras asignadas para agrupar en costales.' }}
            </p>
        </div>
    @else
        {{-- Cabecera oficial + datos de despacho --}}
        <section class="sp-hero" aria-label="Resumen de la orden de trabajo">
            <div class="sp-hero-top">
                <div class="sp-hero-title-group">
                    <span class="sp-eyebrow">Registro de Costales · Vista Previa</span>
                    <h2 class="sp-hero-title">
                        Orden de Trabajo
                        <span class="sp-wo-pill">{{ $workOrder->work_order_code }}</span>
                        @if($layoutSource === 'imported')
                            <span class="sp-source-badge sp-source-imported"
                                  title="Importado por {{ $importedByName ?? 'Usuario' }}{{ !empty($importedAt) ? " el {$importedAt}" : '' }}">
                                ✓ Acomodo Real Importado
                                @if(!empty($importedByName))
                                    <small>· {{ $importedByName }}{{ !empty($importedAt) ? " ({$importedAt})" : '' }}</small>
                                @endif
                            </span>
                        @else
                            <span class="sp-source-badge sp-source-automatic">
                                Acomodo Automático
                            </span>
                        @endif
                    </h2>
                </div>
                <div class="sp-meta-chips">
                    <span class="sp-meta-chip">
                        <span class="sp-meta-label">Proyecto:</span>
                        <strong>{{ $proyectoNombre ?: '—' }}</strong>
                    </span>
                    <span class="sp-meta-chip">
                        <span class="sp-meta-label">Enviado desde:</span>
                        <strong>{{ $sentFrom ?: '—' }}</strong>
                    </span>
                    <span class="sp-meta-chip">
                        <span class="sp-meta-label">Geólogo:</span>
                        <strong>{{ $geologo ?: 'No Capturado' }}</strong>
                    </span>
                    <span class="sp-meta-chip">
                        <span class="sp-meta-label">Fecha de Envío:</span>
                        <strong>{{ !empty($sentDate) ? $sentDate : 'Pendiente' }}</strong>
                    </span>
                </div>
            </div>

            {{-- KPIs compactos --}}
            <div class="sp-kpi-grid">
                <div class="sp-kpi-card">
                    <span class="sp-kpi-label">Total Muestras</span>
                    <span class="sp-kpi-value">{{ $totalSamples }}</span>
                </div>
                <div class="sp-kpi-card">
                    <span class="sp-kpi-label">Total Costales</span>
                    <span class="sp-kpi-value">{{ $totalSacks }}</span>
                </div>
                <div class="sp-kpi-card">
                    <span class="sp-kpi-label">Peso Total</span>
                    <span class="sp-kpi-value">
                        {{ number_format($totalWeight, 2) }} <small>kg</small>
                    </span>
                </div>
                <div class="sp-kpi-card">
                    <span class="sp-kpi-label">Límite / Costal</span>
                    <span class="sp-kpi-value">
                        {{ number_format($maxWeight, 2) }} <small>kg</small>
                    </span>
                </div>
            </div>

            {{-- Desglose de muestras y controles --}}
            @if(($summary['blanks'] ?? 0) > 0 || ($summary['standards'] ?? 0) > 0 || ($summary['duplicates'] ?? 0) > 0 || ($summary['estimated_weights'] ?? 0) > 0)
                <div class="sp-summary-strip">
                    <span class="sp-pill sp-pill-neutral">
                        Originales: <strong>{{ $summary['originals'] ?? 0 }}</strong>
                    </span>
                    @if(($summary['blanks'] ?? 0) > 0)
                        <span class="sp-pill sp-pill-blank">
                            Blancos (BLK): <strong>{{ $summary['blanks'] }}</strong>
                        </span>
                    @endif
                    @if(($summary['standards'] ?? 0) > 0)
                        <span class="sp-pill sp-pill-standard">
                            Estándares (STD): <strong>{{ $summary['standards'] }}</strong>
                        </span>
                    @endif
                    @if(($summary['duplicates'] ?? 0) > 0)
                        <span class="sp-pill sp-pill-duplicate">
                            Duplicados (DUP): <strong>{{ $summary['duplicates'] }}</strong>
                        </span>
                    @endif
                    @if(($summary['estimated_weights'] ?? 0) > 0)
                        <span class="sp-pill sp-pill-estimated" title="Muestras sin peso de báscula calculadas mediante factor de CoreSize / configuración">
                            ~ {{ $summary['estimated_weights'] }} con peso estimado
                        </span>
                    @endif
                </div>
            @endif
        </section>

        @if($hasStaleImport)
            <div class="sp-alert sp-alert-warning" role="status">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                </svg>
                <div>
                    <strong>Acomodo anterior desactualizado:</strong>
                    Las muestras de esta Work Order cambiaron después de la última importación. Se muestra temporalmente el acomodo automático; vuelve a importar la plantilla actualizada si deseas registrar un acomodo manual.
                </div>
            </div>
        @endif

        @if(!empty($overweightSacks))
            @php
                $overweightLabels = implode(', ', array_map(
                    fn (array $s): string => "Costal {$s['number']} con " . number_format((float) $s['weight'], 2) . ' kg',
                    $overweightSacks
                ));
            @endphp
            <div class="sp-alert sp-alert-danger" role="alert">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-8-5a.75.75 0 01.75.75v4.5a.75.75 0 01-1.5 0v-4.5A.75.75 0 0110 5zm0 10a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                </svg>
                <div>
                    <strong>Advertencia de peso:</strong>
                    {{ count($overweightSacks) }} costal(es) superan el límite configurado de {{ number_format($maxWeight, 2) }} kg ({{ $overweightLabels }}).
                </div>
            </div>
        @endif

        {{-- Bloques de 5 costales (fieles al formato PDF/Excel) --}}
        <div class="sp-blocks">
            @foreach($blocks as $blockIndex => $blockSacks)
                @php
                    $firstNum = $blockSacks[0]['number'] ?? ($blockIndex * 5 + 1);
                    $lastNum  = $blockSacks[count($blockSacks) - 1]['number'] ?? $firstNum;
                @endphp

                <section class="sp-block" aria-label="Bloque de costales {{ $firstNum }} a {{ $lastNum }}">
                    @if(count($blocks) > 1)
                        <div class="sp-block-caption">
                            <span>Bloque {{ $blockIndex + 1 }}</span>
                            <span class="sp-block-range">
                                {{ $firstNum === $lastNum ? "Costal {$firstNum}" : "Costales {$firstNum}–{$lastNum}" }}
                            </span>
                        </div>
                    @endif

                    <div class="sp-block-grid">
                        @foreach($blockSacks as $sack)
                            @php
                                $pct          = (float) ($sack['weight_pct'] ?? 0);
                                $displayPct   = (float) ($sack['raw_weight_pct'] ?? $pct);
                                $isOverweight = !empty($sack['is_overweight']);
                                $weightState  = $isOverweight || $displayPct > 95 ? 'high' : ($displayPct >= 80 ? 'mid' : 'low');
                                $coreSize     = $sack['core_size'] ?? null;
                                $coreClass    = $coreSize ? strtolower($coreSize) : 'control';
                                $totalMeters  = (float) ($sack['total_meters'] ?? 0);
                                $maxMeters    = $sack['max_meters'] ?? null;
                            @endphp

                            <article class="sp-sack-card {{ $isOverweight ? 'is-overweight' : '' }}">
                                <header class="sp-sack-header">
                                    <span class="sp-sack-title">COSTAL {{ $sack['number'] }}</span>
                                    <span class="sp-sack-count" title="{{ $sack['sample_count'] }} muestra(s) en este costal">
                                        {{ $sack['sample_count'] }} {{ $sack['sample_count'] === 1 ? 'muestra' : 'muestras' }}
                                    </span>
                                </header>

                                <div class="sp-sack-metrics">
                                    <div class="sp-metrics-row">
                                        <span class="sp-core-badge sp-core-{{ $coreClass }}"
                                              title="{{ $coreSize ? "Diámetro predominante: {$coreSize}" : 'Costal exclusivo de muestras de control' }}">
                                            {{ $coreSize ?? 'Control' }}
                                        </span>
                                        <span class="sp-meters-text"
                                              title="{{ $maxMeters !== null ? "Metraje acumulado vs referencia {$coreSize} (máx. {$maxMeters} m)" : 'Metraje acumulado en el costal' }}">
                                            @if($coreSize !== null && $maxMeters !== null && $totalMeters > 0)
                                                {{ number_format($totalMeters, 2) }} / {{ number_format($maxMeters, 0) }} m
                                            @elseif($totalMeters > 0)
                                                {{ number_format($totalMeters, 2) }} m
                                            @else
                                                0.00 m
                                            @endif
                                        </span>
                                    </div>

                                    <div class="sp-weight-row">
                                        <span class="sp-weight-label"
                                              title="{{ !empty($sack['has_estimated_weight']) ? 'Incluye al menos una muestra con peso estimado por factor' : 'Pesos registrados en báscula' }}">
                                            @if(!empty($sack['has_estimated_weight']))
                                                <span class="sp-est-mark" aria-label="Peso estimado">~</span>
                                            @endif
                                            <strong>{{ number_format($sack['weight'], 2) }}</strong>
                                            <span class="sp-weight-max">/ {{ number_format($sack['max_weight'], 2) }} kg</span>
                                        </span>
                                        <span class="sp-weight-pct sp-pct-{{ $weightState }}">{{ number_format($displayPct, 0) }}%</span>
                                    </div>

                                    <div class="sp-progress-track" role="progressbar"
                                         aria-valuenow="{{ number_format($sack['weight'], 2) }}"
                                         aria-valuemin="0"
                                         aria-valuemax="{{ number_format($sack['max_weight'], 2) }}"
                                         aria-label="Peso del costal {{ $sack['number'] }}">
                                        <div class="sp-progress-fill sp-fill-{{ $weightState }}" style="width: {{ min(100, $pct) }}%;"></div>
                                    </div>
                                </div>

                                <ul class="sp-sample-list">
                                    @foreach($sack['items'] as $item)
                                        @php
                                            $tooltipParts = ["Muestra: {$item['sample_number']}"];
                                            if (!empty($item['control_label'])) {
                                                $detail = !empty($item['control_detail']) ? " ({$item['control_detail']})" : '';
                                                $tooltipParts[] = "Control: {$item['control_label']}{$detail}";
                                            } elseif (!empty($item['core_size'])) {
                                                $tooltipParts[] = "CoreSize: {$item['core_size']}";
                                            }
                                            if (($item['meters'] ?? 0) > 0) {
                                                $tooltipParts[] = 'Longitud: ' . number_format((float) $item['meters'], 2) . ' m';
                                            }
                                            $weightSuffix = !empty($item['is_estimated_weight']) ? ' (estimado)' : ' (báscula)';
                                            $tooltipParts[] = 'Peso: ' . number_format((float) $item['weight'], 3) . ' kg' . $weightSuffix;
                                            if (!empty($item['is_series_start'])) {
                                                $tooltipParts[] = 'Inicio de nueva serie / salto de folio';
                                            }
                                        @endphp
                                        <li class="sp-sample-row {{ !empty($item['is_series_start']) ? 'is-series-start' : '' }}"
                                            title="{{ implode(' · ', $tooltipParts) }}">
                                            <span class="sp-sample-code">
                                                @if(!empty($item['is_series_start']))
                                                    <span class="sp-series-dot" aria-hidden="true"></span>
                                                @endif
                                                <span class="sp-sample-number">{{ $item['sample_number'] }}</span>
                                            </span>

                                            @if(!empty($item['control_short']))
                                                @php
                                                    $badgeClass = match ($item['control_type']) {
                                                        'BLANK'     => 'sp-qc-blank',
                                                        'STANDARD'  => 'sp-qc-standard',
                                                        'DUPLICATE' => 'sp-qc-duplicate',
                                                        default     => 'sp-qc-neutral',
                                                    };
                                                @endphp
                                                <span class="sp-qc-badge {{ $badgeClass }}">
                                                    {{ $item['control_short'] }}
                                                </span>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>

        {{-- Leyenda + nota de exportación --}}
        <footer class="sp-footer">
            <div class="sp-legend" aria-label="Leyenda visual">
                <span class="sp-legend-item">
                    <span class="sp-swatch-series" aria-hidden="true"></span>
                    Inicio de nueva serie o salto numérico
                </span>
                <span class="sp-legend-item">
                    <span class="sp-qc-badge sp-qc-blank">BLK</span>
                    Blanco
                </span>
                <span class="sp-legend-item">
                    <span class="sp-qc-badge sp-qc-standard">STD</span>
                    Estándar
                </span>
                <span class="sp-legend-item">
                    <span class="sp-qc-badge sp-qc-duplicate">DUP</span>
                    Duplicado
                </span>
                <span class="sp-legend-item">
                    <span class="sp-est-mark" aria-hidden="true">~</span>
                    Peso estimado por factor
                </span>
            </div>

            <div class="sp-export-note">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd" />
                </svg>
                <span>
                    Los indicadores de peso, metraje y etiquetas QC (<strong>BLK</strong>, <strong>STD</strong>, <strong>DUP</strong>) son únicamente de apoyo visual.
                    Al presionar <strong>Exportar a Excel</strong>, se descargará la plantilla oficial intacta solo con el acomodo de folios.
                </span>
            </div>
        </footer>
    @endif
</div>

<style>
.sp-root {
    --sp-navy: #2E5C8A;
    --sp-navy-dark: #1B365D;
    --sp-bg: #ffffff;
    --sp-surface: #f8fafc;
    --sp-surface-alt: #f1f5f9;
    --sp-border: #e2e8f0;
    --sp-text: #0f172a;
    --sp-text-muted: #475569;
    --sp-text-subtle: #64748b;
    --sp-cell-bg: #f8fafc;
    --sp-cell-border: #e2e8f0;
    --sp-series-bg: #FCE4D6;
    --sp-series-text: #782800;
    --sp-series-border: #ED7D31;

    container: sp-modal / inline-size;
    font-family: ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    color: var(--sp-text);
    display: flex;
    flex-direction: column;
    gap: 1rem;
    font-variant-numeric: tabular-nums;
}

.dark .sp-root {
    --sp-bg: #18181b;
    --sp-surface: #27272a;
    --sp-surface-alt: #1f1f23;
    --sp-border: #3f3f46;
    --sp-text: #f4f4f5;
    --sp-text-muted: #d4d4d8;
    --sp-text-subtle: #a1a1aa;
    --sp-cell-bg: #27272a;
    --sp-cell-border: #3f3f46;
    --sp-series-bg: rgba(237, 125, 49, 0.22);
    --sp-series-text: #fed7aa;
    --sp-series-border: #fb923c;
}

/* ── Empty / Error ── */
.sp-empty {
    background: var(--sp-surface);
    border: 1px dashed var(--sp-border);
    border-radius: 12px;
    padding: 2.25rem 1.5rem;
    text-align: center;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 0.5rem;
}
.sp-empty-icon {
    inline-size: 44px;
    block-size: 44px;
    border-radius: 9999px;
    background: rgba(46, 92, 138, 0.12);
    color: var(--sp-navy);
    display: flex;
    align-items: center;
    justify-content: center;
    margin-block-end: 0.25rem;
}
.sp-empty-icon svg { inline-size: 22px; block-size: 22px; display: block; }
.sp-empty-title { margin: 0; font-size: 0.95rem; font-weight: 700; color: var(--sp-text); }
.sp-empty-text { margin: 0; font-size: 0.84rem; color: var(--sp-text-muted); max-inline-size: 48ch; }

/* ── Hero / Summary ── */
.sp-hero {
    background: var(--sp-surface);
    border: 1px solid var(--sp-border);
    border-radius: 12px;
    overflow: hidden;
}
.sp-hero-top {
    background: linear-gradient(135deg, #1B365D 0%, #2E5C8A 100%);
    color: #ffffff;
    padding: 0.875rem 1.125rem;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem 1.25rem;
}
.sp-hero-title-group {
    display: flex;
    flex-direction: column;
    gap: 0.2rem;
    min-inline-size: 0;
}
.sp-eyebrow {
    font-size: 0.68rem;
    font-weight: 600;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: #bfdbfe;
}
.sp-hero-title {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 700;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
    color: #ffffff;
}
.sp-wo-pill {
    display: inline-flex;
    align-items: center;
    padding: 0.15rem 0.55rem;
    border-radius: 6px;
    background: rgba(255, 255, 255, 0.16);
    border: 1px solid rgba(255, 255, 255, 0.26);
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.9rem;
    font-weight: 700;
    letter-spacing: 0.02em;
}
.sp-source-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    padding: 0.18rem 0.6rem;
    border-radius: 9999px;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.01em;
}
.sp-source-badge small {
    font-weight: 500;
    opacity: 0.9;
}
.sp-source-imported {
    background: rgba(16, 185, 129, 0.22);
    border: 1px solid rgba(110, 231, 183, 0.5);
    color: #d1fae5;
}
.sp-source-automatic {
    background: rgba(255, 255, 255, 0.12);
    border: 1px solid rgba(255, 255, 255, 0.2);
    color: #e2e8f0;
}

/* Alerts */
.sp-alert {
    display: flex;
    align-items: flex-start;
    gap: 0.6rem;
    padding: 0.68rem 0.9rem;
    border-radius: 10px;
    font-size: 0.78rem;
    line-height: 1.4;
    border: 1px solid transparent;
}
.sp-alert svg {
    inline-size: 18px;
    block-size: 18px;
    flex-shrink: 0;
    margin-block-start: 1px;
    display: block;
}
.sp-alert-warning {
    background: #fffbeb;
    border-color: #fde68a;
    color: #92400e;
}
.sp-alert-warning svg { color: #d97706; }
.sp-alert-danger {
    background: #fef2f2;
    border-color: #fecaca;
    color: #991b1b;
}
.sp-alert-danger svg { color: #dc2626; }
.dark .sp-alert-warning {
    background: rgba(245, 158, 11, 0.14);
    border-color: rgba(251, 191, 36, 0.35);
    color: #fde68a;
}
.dark .sp-alert-warning svg { color: #fbbf24; }
.dark .sp-alert-danger {
    background: rgba(239, 68, 68, 0.14);
    border-color: rgba(248, 113, 113, 0.35);
    color: #fecaca;
}
.dark .sp-alert-danger svg { color: #f87171; }
.sp-meta-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem 0.85rem;
    font-size: 0.78rem;
    color: #e2e8f0;
}
.sp-meta-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
}
.sp-meta-label { color: #bfdbfe; }
.sp-meta-chip strong { color: #ffffff; font-weight: 600; }

/* KPI Grid */
.sp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1px;
    background: var(--sp-border);
    border-block-start: 1px solid rgba(255, 255, 255, 0.1);
}
@container sp-modal (inline-size >= 620px) {
    .sp-kpi-grid {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
.sp-kpi-card {
    background: var(--sp-bg);
    padding: 0.65rem 1rem;
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
}
.sp-kpi-label {
    font-size: 0.7rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--sp-text-subtle);
}
.sp-kpi-value {
    font-size: 1.15rem;
    font-weight: 800;
    color: var(--sp-text);
    line-height: 1.2;
}
.sp-kpi-value small {
    font-size: 0.76rem;
    font-weight: 600;
    color: var(--sp-text-subtle);
}

/* Breakdown strip */
.sp-summary-strip {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
    padding: 0.55rem 1rem;
    background: var(--sp-surface-alt);
    border-block-start: 1px solid var(--sp-border);
}
.sp-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.25rem;
    padding: 0.15rem 0.55rem;
    border-radius: 9999px;
    font-size: 0.73rem;
    font-weight: 500;
    border: 1px solid transparent;
}
.sp-pill-neutral { background: var(--sp-bg); border-color: var(--sp-border); color: var(--sp-text-muted); }
.sp-pill-blank { background: #e0f2fe; border-color: #bae6fd; color: #0369a1; }
.sp-pill-standard { background: #ede9fe; border-color: #ddd6fe; color: #6d28d9; }
.sp-pill-duplicate { background: #fef3c7; border-color: #fde68a; color: #b45309; }
.sp-pill-estimated { background: var(--sp-bg); border-color: var(--sp-border); color: var(--sp-text-subtle); margin-inline-start: auto; }

.dark .sp-pill-blank { background: rgba(14, 165, 233, 0.18); border-color: rgba(56, 189, 248, 0.32); color: #7dd3fc; }
.dark .sp-pill-standard { background: rgba(139, 92, 246, 0.18); border-color: rgba(167, 139, 250, 0.32); color: #c4b5fd; }
.dark .sp-pill-duplicate { background: rgba(245, 158, 11, 0.18); border-color: rgba(251, 191, 36, 0.32); color: #fcd34d; }

/* ── Sacks Grid (5 per block) ── */
.sp-blocks {
    display: flex;
    flex-direction: column;
    gap: 1.15rem;
}
.sp-block {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}
.sp-block-caption {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--sp-text-subtle);
    padding-inline: 0.15rem;
}
.sp-block-range {
    font-weight: 600;
    color: var(--sp-navy);
}
.dark .sp-block-range { color: #93c5fd; }

.sp-block-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 0.75rem;
    align-items: start;
}
@container sp-modal (inline-size >= 420px) {
    .sp-block-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@container sp-modal (inline-size >= 680px) {
    .sp-block-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
@container sp-modal (inline-size >= 940px) {
    .sp-block-grid {
        grid-template-columns: repeat(5, minmax(0, 1fr));
    }
}

.sp-sack-card {
    background: var(--sp-bg);
    border: 1px solid var(--sp-border);
    border-radius: 10px;
    overflow: hidden;
    display: grid;
    grid-template-rows: auto auto 1fr;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.05);
    min-inline-size: 0;
}
.sp-sack-card.is-overweight {
    border-color: #ef4444;
    box-shadow: 0 0 0 1px rgba(239, 68, 68, 0.22);
}
.dark .sp-sack-card.is-overweight {
    border-color: #f87171;
    box-shadow: 0 0 0 1px rgba(248, 113, 113, 0.25);
}
.sp-sack-header {
    background: var(--sp-navy);
    color: #ffffff;
    padding: 0.5rem 0.65rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.35rem;
    border-block-end: 1px solid var(--sp-navy-dark);
}
.sp-sack-title {
    font-size: 0.8rem;
    font-weight: 800;
    letter-spacing: 0.03em;
    white-space: nowrap;
}
.sp-sack-count {
    font-size: 0.68rem;
    font-weight: 600;
    padding: 0.1rem 0.42rem;
    border-radius: 9999px;
    background: rgba(255, 255, 255, 0.18);
    color: #f8fafc;
    white-space: nowrap;
}

/* Metrics inside each card */
.sp-sack-metrics {
    background: var(--sp-surface);
    padding: 0.5rem 0.65rem;
    border-block-end: 1px solid var(--sp-border);
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}
.sp-metrics-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.35rem;
}
.sp-core-badge {
    display: inline-flex;
    align-items: center;
    padding: 0.08rem 0.42rem;
    border-radius: 5px;
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.03em;
}
.sp-core-pq { background: #dbeafe; color: #1d4ed8; }
.sp-core-hq { background: #dcfce7; color: #15803d; }
.sp-core-nq { background: #fef3c7; color: #b45309; }
.sp-core-bq { background: #ffe4e6; color: #be123c; }
.sp-core-control { background: #e2e8f0; color: #334155; }

.dark .sp-core-pq { background: rgba(59, 130, 246, 0.22); color: #93c5fd; }
.dark .sp-core-hq { background: rgba(34, 197, 94, 0.22); color: #86efac; }
.dark .sp-core-nq { background: rgba(245, 158, 11, 0.22); color: #fcd34d; }
.dark .sp-core-bq { background: rgba(244, 63, 94, 0.22); color: #fda4af; }
.dark .sp-core-control { background: rgba(148, 163, 184, 0.22); color: #cbd5e1; }

.sp-meters-text {
    font-size: 0.71rem;
    font-weight: 600;
    color: var(--sp-text-muted);
    white-space: nowrap;
}

.sp-weight-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.25rem;
    font-size: 0.74rem;
}
.sp-weight-label { color: var(--sp-text); }
.sp-weight-label strong { font-weight: 700; }
.sp-weight-max { font-size: 0.69rem; color: var(--sp-text-subtle); }
.sp-est-mark { font-weight: 700; color: #d97706; }
.dark .sp-est-mark { color: #fbbf24; }

.sp-weight-pct { font-size: 0.68rem; font-weight: 700; }
.sp-pct-low { color: #059669; }
.sp-pct-mid { color: #d97706; }
.sp-pct-high { color: #dc2626; }
.dark .sp-pct-low { color: #34d399; }
.dark .sp-pct-mid { color: #fbbf24; }
.dark .sp-pct-high { color: #f87171; }

.sp-progress-track {
    inline-size: 100%;
    block-size: 5px;
    border-radius: 9999px;
    background: var(--sp-border);
    overflow: hidden;
}
.sp-progress-fill {
    block-size: 100%;
    border-radius: 9999px;
    transition: width 0.2s ease;
}
.sp-fill-low { background: #10b981; }
.sp-fill-mid { background: #f59e0b; }
.sp-fill-high { background: #ef4444; }

/* Sample rows inside card */
.sp-sample-list {
    list-style: none;
    margin: 0;
    padding: 0.4rem;
    display: flex;
    flex-direction: column;
    gap: 0.28rem;
}
.sp-sample-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.35rem;
    padding: 0.3rem 0.45rem;
    border-radius: 6px;
    background: var(--sp-cell-bg);
    border: 1px solid var(--sp-cell-border);
    min-inline-size: 0;
    font-size: 0.78rem;
    line-height: 1.25;
}
.sp-sample-row.is-series-start {
    background: var(--sp-series-bg);
    color: var(--sp-series-text);
    border-color: var(--sp-series-border);
    font-weight: 700;
}
.sp-sample-code {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    min-inline-size: 0;
}
.sp-series-dot {
    inline-size: 6px;
    block-size: 6px;
    border-radius: 9999px;
    background: var(--sp-series-border);
    flex-shrink: 0;
}
.sp-sample-number {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.sp-sample-row.is-series-start .sp-sample-number {
    font-weight: 800;
}

.sp-qc-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 0.08rem 0.35rem;
    border-radius: 4px;
    font-size: 0.63rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    flex-shrink: 0;
    line-height: 1.2;
}
.sp-qc-blank { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
.sp-qc-standard { background: #ede9fe; color: #6d28d9; border: 1px solid #ddd6fe; }
.sp-qc-duplicate { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
.sp-qc-neutral { background: var(--sp-surface-alt); color: var(--sp-text-muted); border: 1px solid var(--sp-border); }

.dark .sp-qc-blank { background: rgba(14, 165, 233, 0.22); color: #7dd3fc; border-color: rgba(56, 189, 248, 0.35); }
.dark .sp-qc-standard { background: rgba(139, 92, 246, 0.22); color: #c4b5fd; border-color: rgba(167, 139, 250, 0.35); }
.dark .sp-qc-duplicate { background: rgba(245, 158, 11, 0.22); color: #fcd34d; border-color: rgba(251, 191, 36, 0.35); }

/* ── Footer / Legend ── */
.sp-footer {
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
    padding-block-start: 0.25rem;
}
.sp-legend {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.55rem 1rem;
    font-size: 0.74rem;
    color: var(--sp-text-muted);
    padding: 0.55rem 0.75rem;
    background: var(--sp-surface);
    border: 1px solid var(--sp-border);
    border-radius: 8px;
}
.sp-legend-item {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.sp-swatch-series {
    inline-size: 12px;
    block-size: 12px;
    border-radius: 3px;
    background: var(--sp-series-bg);
    border: 1.5px solid var(--sp-series-border);
    display: inline-block;
}
.sp-export-note {
    display: flex;
    align-items: flex-start;
    gap: 0.5rem;
    padding: 0.6rem 0.8rem;
    border-radius: 8px;
    background: rgba(46, 92, 138, 0.08);
    border: 1px solid rgba(46, 92, 138, 0.2);
    color: var(--sp-text-muted);
    font-size: 0.75rem;
    line-height: 1.4;
}
.dark .sp-export-note {
    background: rgba(59, 130, 246, 0.12);
    border-color: rgba(96, 165, 250, 0.25);
}
.sp-export-note svg {
    inline-size: 16px;
    block-size: 16px;
    flex-shrink: 0;
    margin-block-start: 1px;
    color: var(--sp-navy);
    display: block;
}
.dark .sp-export-note svg { color: #93c5fd; }
</style>
