@php
    $report = is_array($report ?? null) ? $report : null;
@endphp

@if(! empty($report))
    @php
        $isValid    = (bool) ($report['is_valid'] ?? false);
        $fatalError = $report['fatal_error'] ?? null;
        $summary    = $report['summary'] ?? [];
        $errors     = $report['errors'] ?? [];
        $warnings   = $report['warnings'] ?? [];
        $plainText  = (string) ($report['plain_text_report'] ?? '');

        $totalSacks   = (int) ($summary['total_sacks'] ?? 0);
        $matched      = (int) ($summary['total_samples_matched'] ?? 0);
        $expected     = (int) ($summary['total_samples_expected'] ?? 0);
        $errorCount   = (int) ($summary['error_count'] ?? 0);
        $warningCount = (int) ($summary['warning_count'] ?? count($warnings));

        $duplicateHeaders   = $errors['duplicate_headers'] ?? [];
        $discontinuousSacks = $errors['discontinuous_sacks'] ?? [];
        $foreignSamples     = $errors['foreign_samples'] ?? [];
        $duplicateSamples   = $errors['duplicate_samples'] ?? [];
        $missingSamples     = $errors['missing_samples'] ?? [];
    @endphp

    <div class="sid-root">
        @if($fatalError !== null)
            {{-- Error crítico temprano (WO distinta, archivo corrupto, sin encabezados, etc.) --}}
            <div class="sid-banner sid-banner-danger" role="alert">
                <div class="sid-banner-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-8-5a.75.75 0 01.75.75v4.5a.75.75 0 01-1.5 0v-4.5A.75.75 0 0110 5zm0 10a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                    </svg>
                </div>
                <div class="sid-banner-body">
                    <h4 class="sid-banner-title">Archivo no compatible</h4>
                    <p class="sid-banner-text">{{ $fatalError }}</p>
                    <p class="sid-banner-hint">Verifica que estés subiendo la plantilla Excel correcta (celda <strong>E2</strong>) y reemplaza el archivo arriba.</p>
                </div>
            </div>
        @elseif($isValid)
            {{-- Archivo validado 100% --}}
            <div class="sid-banner sid-banner-success" role="status">
                <div class="sid-banner-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.857-9.809a.75.75 0 00-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 10-1.06 1.061l2.5 2.5a.75.75 0 001.137-.089l4-5.5z" clip-rule="evenodd" />
                    </svg>
                </div>
                <div class="sid-banner-body">
                    <h4 class="sid-banner-title">Archivo validado correctamente</h4>
                    <p class="sid-banner-text">
                        Listo para guardar: <strong>{{ $totalSacks }}</strong> costales y <strong>{{ $matched }}</strong> muestras verificadas 1 a 1.
                    </p>
                </div>
            </div>

            <div class="sid-kpi-grid">
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Muestras leídas</span>
                    <span class="sid-kpi-value sid-val-ok">{{ $matched }} / {{ $expected }}</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Costales</span>
                    <span class="sid-kpi-value">{{ $totalSacks }}</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Errores</span>
                    <span class="sid-kpi-value sid-val-ok">0</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Advertencias peso</span>
                    <span class="sid-kpi-value {{ $warningCount > 0 ? 'sid-val-warn' : '' }}">{{ $warningCount }}</span>
                </div>
            </div>

            @if(! empty($warnings))
                <div class="sid-group sid-group-warn">
                    <div class="sid-group-head">
                        <span class="sid-group-title">Advertencias de peso (no bloqueantes)</span>
                        <span class="sid-badge sid-badge-warn">{{ count($warnings) }}</span>
                    </div>
                    <ul class="sid-warn-list">
                        @foreach($warnings as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                    <p class="sid-warn-footnote">
                        Estas advertencias de peso no bloquean la importación; puedes guardar el acomodo físico real.
                    </p>
                </div>
            @endif
        @else
            {{-- Diagnóstico completo con errores bloqueantes --}}
            <div class="sid-banner sid-banner-danger" role="alert">
                <div class="sid-banner-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-8-5a.75.75 0 01.75.75v4.5a.75.75 0 01-1.5 0v-4.5A.75.75 0 0110 5zm0 10a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                    </svg>
                </div>
                <div class="sid-banner-body">
                    <h4 class="sid-banner-title">Se encontraron {{ $errorCount }} error(es) en el archivo</h4>
                    <p class="sid-banner-text">
                        Corrige todos los puntos en tu Excel y vuelve a cargarlo en este mismo panel.
                    </p>
                </div>
                @if($plainText !== '')
                    <div class="sid-copy-wrap"
                         x-data="{
                             copied: false,
                             reportText: {{ \Illuminate\Support\Js::from($plainText) }},
                             copyReport() {
                                 const done = () => { this.copied = true; setTimeout(() => this.copied = false, 2000); };
                                 if (navigator.clipboard && window.isSecureContext) {
                                     navigator.clipboard.writeText(this.reportText).then(done).catch(() => this.fallbackCopy(done));
                                 } else {
                                     this.fallbackCopy(done);
                                 }
                             },
                             fallbackCopy(done) {
                                 const ta = document.createElement('textarea');
                                 ta.value = this.reportText;
                                 ta.style.position = 'fixed';
                                 ta.style.opacity = '0';
                                 document.body.appendChild(ta);
                                 ta.select();
                                 try { document.execCommand('copy'); done(); } catch (e) {}
                                 document.body.removeChild(ta);
                             }
                         }">
                        <button type="button" class="sid-copy-btn" @click="copyReport()">
                            <template x-if="!copied">
                                <span class="sid-copy-inner">
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path d="M7 3.5A1.5 1.5 0 018.5 2h3.879a1.5 1.5 0 011.06.44l3.122 3.12A1.5 1.5 0 0117 6.622V12.5a1.5 1.5 0 01-1.5 1.5h-1v-3.379a3 3 0 00-.879-2.121L10.5 5.379A3 3 0 008.379 4.5H7v-1z" />
                                        <path d="M4.5 6A1.5 1.5 0 003 7.5v9A1.5 1.5 0 004.5 18h7a1.5 1.5 0 001.5-1.5v-5.879a1.5 1.5 0 00-.44-1.06L9.44 6.439A1.5 1.5 0 008.378 6H4.5z" />
                                    </svg>
                                    Copiar resumen
                                </span>
                            </template>
                            <template x-if="copied">
                                <span class="sid-copy-inner">✓ Copiado</span>
                            </template>
                        </button>
                    </div>
                @endif
            </div>

            <div class="sid-kpi-grid">
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Muestras válidas</span>
                    <span class="sid-kpi-value">{{ $matched }} / {{ $expected }}</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Costales</span>
                    <span class="sid-kpi-value">{{ $totalSacks }}</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Errores</span>
                    <span class="sid-kpi-value sid-val-danger">{{ $errorCount }}</span>
                </div>
                <div class="sid-kpi-card">
                    <span class="sid-kpi-label">Advertencias</span>
                    <span class="sid-kpi-value {{ $warningCount > 0 ? 'sid-val-warn' : '' }}">{{ $warningCount }}</span>
                </div>
            </div>

            <div class="sid-scroll">
                @if(! empty($duplicateHeaders))
                    <section class="sid-group sid-group-danger">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Encabezados de costal duplicados</span>
                            <span class="sid-badge sid-badge-danger">{{ count($duplicateHeaders) }}</span>
                        </div>
                        <ul class="sid-item-list">
                            @foreach($duplicateHeaders as $hdr)
                                <li class="sid-item-row">
                                    <span class="sid-code-pill">COSTAL {{ $hdr['sack_number'] }}</span>
                                    <span class="sid-loc-text">Repetido en filas {{ implode(', ', $hdr['rows']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if(! empty($discontinuousSacks))
                    <section class="sid-group sid-group-danger">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Costales con numeración discontinua</span>
                            <span class="sid-badge sid-badge-danger">{{ count($discontinuousSacks) }}</span>
                        </div>
                        <ul class="sid-item-list">
                            @foreach($discontinuousSacks as $disc)
                                <li class="sid-item-row">
                                    <span class="sid-code-pill">COSTAL {{ $disc['sack_number'] }}</span>
                                    <span class="sid-loc-text">{{ $disc['message'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if(! empty($foreignSamples))
                    <section class="sid-group sid-group-danger">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Muestras que no pertenecen a esta Work Order</span>
                            <span class="sid-badge sid-badge-danger">{{ count($foreignSamples) }}</span>
                        </div>
                        <ul class="sid-item-list">
                            @foreach($foreignSamples as $item)
                                <li class="sid-item-row">
                                    <span class="sid-code-pill">{{ $item['code'] }}</span>
                                    <span class="sid-loc-text">COSTAL {{ $item['sack_number'] }} · celda <strong>{{ $item['cell'] }}</strong></span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if(! empty($duplicateSamples))
                    <section class="sid-group sid-group-danger">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Muestras duplicadas en el archivo</span>
                            <span class="sid-badge sid-badge-danger">{{ count($duplicateSamples) }}</span>
                        </div>
                        <ul class="sid-item-list">
                            @foreach($duplicateSamples as $dup)
                                @php
                                    $locs = implode(', ', array_map(
                                        fn (array $o): string => "COSTAL {$o['sack_number']} ({$o['cell']})",
                                        $dup['occurrences'] ?? []
                                    ));
                                @endphp
                                <li class="sid-item-row">
                                    <span class="sid-code-pill">{{ $dup['code'] }}</span>
                                    <span class="sid-loc-text">{{ $locs }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if(! empty($missingSamples))
                    <section class="sid-group sid-group-danger">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Muestras faltantes de la Work Order</span>
                            <span class="sid-badge sid-badge-danger">{{ count($missingSamples) }}</span>
                        </div>
                        <div class="sid-missing-grid">
                            @foreach($missingSamples as $code)
                                <span class="sid-code-pill">{{ $code }}</span>
                            @endforeach
                        </div>
                    </section>
                @endif

                @if(! empty($warnings))
                    <section class="sid-group sid-group-warn">
                        <div class="sid-group-head">
                            <span class="sid-group-title">Advertencias de peso (no bloqueantes)</span>
                            <span class="sid-badge sid-badge-warn">{{ count($warnings) }}</span>
                        </div>
                        <ul class="sid-warn-list">
                            @foreach($warnings as $warning)
                                <li>{{ $warning }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            </div>
        @endif
    </div>

    <style>
    .sid-root {
        --sid-navy: #2E5C8A;
        --sid-bg: #ffffff;
        --sid-surface: #f8fafc;
        --sid-border: #e2e8f0;
        --sid-text: #0f172a;
        --sid-text-muted: #475569;
        --sid-text-subtle: #64748b;

        font-family: ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
        font-variant-numeric: tabular-nums;
        color: var(--sid-text);
        display: flex;
        flex-direction: column;
        gap: 0.75rem;
        margin-block-start: 0.25rem;
    }

    .dark .sid-root {
        --sid-bg: #18181b;
        --sid-surface: #27272a;
        --sid-border: #3f3f46;
        --sid-text: #f4f4f5;
        --sid-text-muted: #d4d4d8;
        --sid-text-subtle: #a1a1aa;
    }

    .sid-banner {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-start;
        gap: 0.65rem;
        padding: 0.75rem 0.9rem;
        border-radius: 10px;
        border: 1px solid transparent;
    }
    .sid-banner-danger {
        background: #fef2f2;
        border-color: #fecaca;
        color: #991b1b;
    }
    .sid-banner-success {
        background: #ecfdf5;
        border-color: #a7f3d0;
        color: #065f46;
    }
    .dark .sid-banner-danger {
        background: rgba(239, 68, 68, 0.14);
        border-color: rgba(248, 113, 113, 0.35);
        color: #fecaca;
    }
    .dark .sid-banner-success {
        background: rgba(16, 185, 129, 0.14);
        border-color: rgba(52, 211, 153, 0.35);
        color: #a7f3d0;
    }

    .sid-banner-icon {
        inline-size: 20px;
        block-size: 20px;
        flex-shrink: 0;
        margin-block-start: 1px;
    }
    .sid-banner-icon svg { inline-size: 20px; block-size: 20px; display: block; }
    .sid-banner-body { flex: 1 1 220px; min-inline-size: 0; }
    .sid-banner-title { margin: 0; font-size: 0.86rem; font-weight: 700; line-height: 1.3; }
    .sid-banner-text { margin: 0.18rem 0 0; font-size: 0.78rem; line-height: 1.4; opacity: 0.95; }
    .sid-banner-hint { margin: 0.28rem 0 0; font-size: 0.74rem; line-height: 1.35; opacity: 0.85; }

    .sid-copy-wrap { flex-shrink: 0; margin-inline-start: auto; }
    .sid-copy-btn {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.35rem 0.65rem;
        border-radius: 7px;
        font-size: 0.74rem;
        font-weight: 600;
        background: #ffffff;
        color: #991b1b;
        border: 1px solid #fca5a5;
        cursor: pointer;
        transition: background-color 0.15s ease;
    }
    .sid-copy-btn:hover { background: #fee2e2; }
    .dark .sid-copy-btn {
        background: rgba(24, 24, 27, 0.75);
        color: #fecaca;
        border-color: rgba(248, 113, 113, 0.45);
    }
    .dark .sid-copy-btn:hover { background: rgba(239, 68, 68, 0.25); }
    .sid-copy-inner { display: inline-flex; align-items: center; gap: 0.35rem; }
    .sid-copy-inner svg { inline-size: 14px; block-size: 14px; display: block; }

    .sid-kpi-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1px;
        background: var(--sid-border);
        border: 1px solid var(--sid-border);
        border-radius: 9px;
        overflow: hidden;
    }
    @media (min-width: 560px) {
        .sid-kpi-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }
    .sid-kpi-card {
        background: var(--sid-bg);
        padding: 0.5rem 0.75rem;
        display: flex;
        flex-direction: column;
        gap: 0.1rem;
    }
    .sid-kpi-label {
        font-size: 0.66rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: var(--sid-text-subtle);
    }
    .sid-kpi-value { font-size: 0.96rem; font-weight: 800; color: var(--sid-text); }
    .sid-val-ok { color: #059669; }
    .sid-val-warn { color: #d97706; }
    .sid-val-danger { color: #dc2626; }
    .dark .sid-val-ok { color: #34d399; }
    .dark .sid-val-warn { color: #fbbf24; }
    .dark .sid-val-danger { color: #f87171; }

    .sid-scroll {
        max-block-size: 320px;
        overflow-y: auto;
        scrollbar-gutter: stable;
        overscroll-behavior: contain;
        display: flex;
        flex-direction: column;
        gap: 0.6rem;
        padding-inline-end: 0.15rem;
    }

    .sid-group {
        background: var(--sid-surface);
        border: 1px solid var(--sid-border);
        border-radius: 9px;
        padding: 0.6rem 0.75rem;
        display: flex;
        flex-direction: column;
        gap: 0.45rem;
    }
    .sid-group-danger { border-inline-start: 3px solid #ef4444; }
    .sid-group-warn { border-inline-start: 3px solid #f59e0b; }

    .sid-group-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem;
    }
    .sid-group-title { font-size: 0.78rem; font-weight: 700; color: var(--sid-text); }

    .sid-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-inline-size: 22px;
        padding: 0.08rem 0.45rem;
        border-radius: 9999px;
        font-size: 0.69rem;
        font-weight: 800;
    }
    .sid-badge-danger { background: #fee2e2; color: #b91c1c; }
    .sid-badge-warn { background: #fef3c7; color: #b45309; }
    .dark .sid-badge-danger { background: rgba(239, 68, 68, 0.25); color: #fca5a5; }
    .dark .sid-badge-warn { background: rgba(245, 158, 11, 0.25); color: #fcd34d; }

    .sid-item-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 0.3rem;
    }
    .sid-item-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.35rem 0.75rem;
        padding: 0.32rem 0.5rem;
        background: var(--sid-bg);
        border: 1px solid var(--sid-border);
        border-radius: 6px;
        font-size: 0.76rem;
    }
    .sid-loc-text { color: var(--sid-text-muted); }

    .sid-missing-grid {
        display: flex;
        flex-wrap: wrap;
        gap: 0.35rem;
    }

    .sid-code-pill {
        display: inline-flex;
        align-items: center;
        padding: 0.14rem 0.48rem;
        border-radius: 5px;
        background: var(--sid-bg);
        border: 1px solid var(--sid-border);
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.74rem;
        font-weight: 700;
        color: var(--sid-text);
    }

    .sid-warn-list {
        margin: 0;
        padding-inline-start: 1.15rem;
        font-size: 0.76rem;
        color: var(--sid-text-muted);
        display: flex;
        flex-direction: column;
        gap: 0.2rem;
    }
    .sid-warn-footnote {
        margin: 0.1rem 0 0;
        font-size: 0.72rem;
        color: var(--sid-text-subtle);
    }
    </style>
@endif
