<script lang="ts">
    import { untrack } from 'svelte';
    import { Link, page, router } from '@inertiajs/svelte';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import ChevronLeft from '@lucide/svelte/icons/chevron-left';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import Plus from '@lucide/svelte/icons/plus';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { getStatusHint } from '@/lib/statusHints';

    type AttendanceRequestType = 'BOTH' | 'CLOCK_OUT' | 'CLOCK_IN';
    type CalendarTone = 'green' | 'yellow' | 'red' | 'leave' | 'holiday' | 'neutral';

    type CalendarDayItem = {
        date: string;
        tone: CalendarTone;
        label: string;
        can_request_attendance: boolean;
        suggested_request_type: AttendanceRequestType | null;
        allowed_request_types: AttendanceRequestType[];
        pending_request_id: number | null;
    };

    type OfficeHistoryItem = {
        id: number;
        date: string;
        attempt_no: number;
        shift: string;
        source: string;
        clock_in_at: string | null;
        clock_out_at: string | null;
        clock_in_status: string;
        clock_out_status: string | null;
        clock_in_flags: string[];
        clock_out_flags: string[];
        clock_in_reject_reason: string | null;
        clock_out_reject_reason: string | null;
        late_minutes: number;
        early_leave_minutes: number;
        clock_in_notes: string | null;
        clock_out_notes: string | null;
        clock_in_photo_url: string | null;
        clock_out_photo_url: string | null;
        clock_in_photo_notice: string | null;
        clock_out_photo_notice: string | null;
    };

    type SalesVisitHistoryItem = {
        id: number;
        date: string;
        outlet_name: string;
        outlet_code: string | null;
        activity_category?: string | null;
        activity_categories?: string[];
        visit_in_at: string | null;
        visit_out_at: string | null;
        visit_status: string;
        verification_status: string;
        is_within_radius: boolean;
        radius_label: string;
    };

    type HistoryProps = {
        office: {
            timezone: string;
        };
        month: string;
        todayDate: string;
        items?: OfficeHistoryItem[];
        attendanceLogs?: OfficeHistoryItem[];
        salesVisits?: SalesVisitHistoryItem[];
        calendarDays?: CalendarDayItem[];
    };

    let {
        office,
        month,
        todayDate,
        items = [],
        attendanceLogs = undefined,
        salesVisits = [],
        calendarDays = [],
    }: HistoryProps = $props();

    const weekdayLabels = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneLeave =
        'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300';
    const toneFraud =
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    const flagLabels: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        OUT_OF_RADIUS_VISIT_OUT: 'Di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        MISSED_VISIT_OUT: 'Belum Visit Out',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        EXACT_CENTER_COORDS: 'Titik GPS persis di pusat lokasi',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
        SHORT_DURATION: 'Kunjungan terlalu singkat',
        FREE_PLACE: 'Kunjungan bebas',
        UNVERIFIED_OUTLET: 'Toko baru belum diverifikasi',
    };

    const calendarLegend: { tone: CalendarTone; dot: string; text: string }[] =
        [
            {
                tone: 'green',
                dot: 'bg-emerald-500',
                text: 'Lengkap',
            },
            {
                tone: 'yellow',
                dot: 'bg-amber-500',
                text: 'Belum lengkap / Menunggu',
            },
            {
                tone: 'red',
                dot: 'bg-red-500',
                text: 'Belum absen',
            },
            {
                tone: 'leave',
                dot: 'bg-blue-500',
                text: 'Cuti / Izin / Sakit',
            },
            {
                tone: 'holiday',
                dot: 'bg-stone-400 dark:bg-stone-500',
                text: 'Libur',
            },
            {
                tone: 'neutral',
                dot: 'bg-muted-foreground/25',
                text: 'Mendatang',
            },
        ];

    function calendarCellClass(tone: CalendarTone): string {
        switch (tone) {
            case 'green':
                return 'border-emerald-300 bg-emerald-50 text-emerald-900 hover:bg-emerald-100 dark:border-emerald-800/70 dark:bg-emerald-950/60 dark:text-emerald-200 dark:hover:bg-emerald-950';
            case 'yellow':
                return 'border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-800/70 dark:bg-amber-950/60 dark:text-amber-200 dark:hover:bg-amber-950';
            case 'red':
                return 'border-red-300 bg-red-50 text-red-800 hover:bg-red-100 dark:border-red-800/70 dark:bg-red-950/60 dark:text-red-200 dark:hover:bg-red-950';
            case 'leave':
                return 'border-blue-300 bg-blue-50 text-blue-800 hover:bg-blue-100 dark:border-blue-800/70 dark:bg-blue-950/60 dark:text-blue-200 dark:hover:bg-blue-950';
            case 'holiday':
                return 'border-stone-300 bg-stone-200/90 text-stone-700 hover:bg-stone-300/80 dark:border-stone-700 dark:bg-stone-800 dark:text-stone-300 dark:hover:bg-stone-700';
            default:
                return 'border-border bg-background text-muted-foreground hover:bg-muted/50';
        }
    }

    function calendarToneBadge(tone: CalendarTone): string {
        switch (tone) {
            case 'green':
                return `${badgeBase} ${toneSuccess}`;
            case 'yellow':
                return `${badgeBase} ${toneWarning}`;
            case 'red':
                return `${badgeBase} ${toneError}`;
            case 'leave':
                return `${badgeBase} ${toneLeave}`;
            case 'holiday':
                return `${badgeBase} border-stone-300 bg-stone-200/90 text-stone-700 dark:border-stone-700 dark:bg-stone-800 dark:text-stone-300`;
            default:
                return `${badgeBase} ${toneNeutral}`;
        }
    }

    function verificationMeta(status: string | null): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'AUTO_APPROVED':
                return {
                    label: 'Otomatis disetujui',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'APPROVED':
                return {
                    label: 'Disetujui',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'PENDING_REVIEW':
                return {
                    label: 'Menunggu cek HR',
                    className: `${badgeBase} ${toneWarning}`,
                };
            case 'REJECTED':
                return {
                    label: 'Ditolak',
                    className: `${badgeBase} ${toneError}`,
                };
            default:
                return { label: '-', className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function visitStatusMeta(status: string): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'IN_PROGRESS':
                return {
                    label: 'Sedang berkunjung',
                    className: `${badgeBase} ${toneInfo}`,
                };
            case 'COMPLETED':
                return {
                    label: 'Selesai',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'CANCELLED':
                return {
                    label: 'Dibatalkan',
                    className: `${badgeBase} ${toneNeutral}`,
                };
            case 'AUTO_CLOSED':
                return {
                    label: 'Ditutup otomatis',
                    className: `${badgeBase} ${toneWarning}`,
                };
            default:
                return {
                    label: status,
                    className: `${badgeBase} ${toneNeutral}`,
                };
        }
    }

    function flagBadge(flag: string): string {
        if (
            [
                'SHARED_DEVICE',
                'IMPOSSIBLE_TRAVEL',
                'REPEATED_COORDS',
                'CONSTANT_ACCURACY',
                'STALE_TIMESTAMP',
            ].includes(flag)
        ) {
            return `${badgeBase} ${toneFraud}`;
        }

        if (flag === 'OFF_DAY_ATTENDANCE') {
            return `${badgeBase} ${toneInfo}`;
        }

        if (
            [
                'OUT_OF_RADIUS',
                'OUT_OF_RADIUS_VISIT_OUT',
                'UNCERTAIN_ACCURACY',
                'LOW_ACCURACY',
                'EARLY_LEAVE',
                'LATE_PERMISSION',
                'MISSED_CLOCK_OUT',
                'MISSED_VISIT_OUT',
                'SHORT_DURATION',
                'UNVERIFIED_OUTLET',
            ].includes(flag)
        ) {
            return `${badgeBase} ${toneWarning}`;
        }

        return `${badgeBase} ${toneNeutral}`;
    }

    function flagLabel(flag: string): string {
        return flagLabels[flag] ?? flag.replaceAll('_', ' ');
    }

    function visitCategoriesOf(visit: SalesVisitHistoryItem): string[] {
        if (
            Array.isArray(visit.activity_categories) &&
            visit.activity_categories.length > 0
        ) {
            return visit.activity_categories.filter(
                (c) => c !== '' && c !== '-',
            );
        }
        if (visit.activity_category && visit.activity_category !== '-') {
            return visit.activity_category
                .split(',')
                .map((s) => s.trim())
                .filter((s) => s !== '' && s !== '-');
        }
        return [];
    }

    function formatDate(value: string): string {
        const [year, m, day] = value.slice(0, 10).split('-');

        return year && m && day ? `${day}-${m}-${year}` : value;
    }

    function formatFullDate(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
    }

    function monthLabel(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            month: 'long',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value}-01T12:00:00Z`));
    }

    function defaultDateForMonth(m: string, today: string): string {
        if (today.slice(0, 7) === m) {
            return today.slice(0, 10);
        }
        return `${m}-01`;
    }

    const isHrAdmin = $derived(
        (page.props.auth.user as { role?: string }).role === 'HR_ADMIN',
    );
    const currentMonth = $derived(todayDate.slice(0, 7));
    const canGoNextMonth = $derived(month < currentMonth);

    const resolvedAttendanceLogs = $derived(attendanceLogs ?? items);
    const resolvedSalesVisits = $derived(salesVisits ?? []);

    // svelte-ignore state_referenced_locally
    let selectedDate = $state(defaultDateForMonth(month, todayDate));

    $effect(() => {
        const activeMonth = month;
        const today = todayDate;
        untrack(() => {
            if (!selectedDate.startsWith(activeMonth)) {
                selectedDate = defaultDateForMonth(activeMonth, today);
            }
        });
    });

    const calendarDayMap = $derived.by(() => {
        const map: Record<string, CalendarDayItem> = {};
        for (const d of calendarDays) {
            map[d.date.slice(0, 10)] = d;
        }
        return map;
    });

    const visitsCountByDate = $derived.by(() => {
        const map: Record<string, number> = {};
        for (const v of resolvedSalesVisits) {
            const key = v.date.slice(0, 10);
            map[key] = (map[key] ?? 0) + 1;
        }
        return map;
    });

    type CalendarGridCell =
        | { kind: 'empty'; key: string }
        | { kind: 'day'; key: string; dayNumber: number; item: CalendarDayItem };

    const calendarCells = $derived.by((): CalendarGridCell[] => {
        const [yearStr, monthStr] = month.split('-');
        const year = Number(yearStr);
        const monthNum = Number(monthStr);
        if (!year || !monthNum) {
            return [];
        }

        const firstDayWeekday =
            (new Date(Date.UTC(year, monthNum - 1, 1, 12)).getUTCDay() + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, monthNum, 0)).getUTCDate();

        const cells: CalendarGridCell[] = [];
        for (let i = 0; i < firstDayWeekday; i += 1) {
            cells.push({ kind: 'empty', key: `empty-${i}` });
        }

        for (let day = 1; day <= daysInMonth; day += 1) {
            const dateStr = `${yearStr}-${monthStr}-${String(day).padStart(2, '0')}`;
            const item = calendarDayMap[dateStr] ?? {
                date: dateStr,
                tone: 'neutral' as CalendarTone,
                label: 'Libur / Mendatang',
                can_request_attendance: false,
                suggested_request_type: null,
                allowed_request_types: [],
                pending_request_id: null,
            };
            cells.push({ kind: 'day', key: dateStr, dayNumber: day, item });
        }

        return cells;
    });

    const selectedCalendarDay = $derived(
        calendarDayMap[selectedDate] ?? null,
    );

    const selectedAttendanceLogs = $derived(
        resolvedAttendanceLogs.filter(
            (i) => i.date.slice(0, 10) === selectedDate,
        ),
    );

    const selectedSalesVisits = $derived(
        resolvedSalesVisits.filter((i) => i.date.slice(0, 10) === selectedDate),
    );

    const quickRequestUrl = $derived.by(() => {
        if (!selectedCalendarDay?.can_request_attendance) {
            return null;
        }
        const base = isHrAdmin ? '/admin/pengajuan-saya' : '/leave';
        const typeQuery = selectedCalendarDay.suggested_request_type
            ? `&type=${encodeURIComponent(selectedCalendarDay.suggested_request_type)}`
            : '';
        return `${base}?tab=absensi&date=${encodeURIComponent(selectedDate)}${typeQuery}`;
    });

    const summaryStats = $derived.by(() => {
        const complete = calendarDays.filter((d) => d.tone === 'green').length;
        const attention = calendarDays.filter(
            (d) => d.tone === 'yellow' || d.tone === 'red',
        ).length;
        const leave = calendarDays.filter((d) => d.tone === 'leave').length;

        return { complete, attention, leave };
    });

    function shiftMonth(delta: number) {
        const [year, monthNumber] = month.split('-').map(Number);
        const cursor = new Date(
            Date.UTC(year, (monthNumber ?? 1) - 1 + delta, 1),
        );
        const nextMonth = `${cursor.getUTCFullYear()}-${String(
            cursor.getUTCMonth() + 1,
        ).padStart(2, '0')}`;

        if (delta > 0 && nextMonth > currentMonth) {
            return;
        }

        router.get(
            '/attendance/history',
            { month: nextMonth },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }
</script>

{#snippet photo(
    url: string | null,
    notice: string | null,
    label: string,
)}
    {#if url}
        <a
            href={url}
            target="_blank"
            rel="noreferrer"
            class="inline-flex h-16 w-16 overflow-hidden rounded-md border border-border bg-muted"
            aria-label={label}
        >
            <img
                src={url}
                alt={label}
                loading="lazy"
                class="h-full w-full object-cover"
            />
        </a>
    {:else}
        <p class="text-[10px] leading-snug text-muted-foreground">
            {notice ?? 'Foto sudah dihapus (lewat 12 bulan)'}
        </p>
    {/if}
{/snippet}

<AppHead title="Riwayat Absensi" />

<div
    class="mx-auto flex w-full flex-col gap-4 {isHrAdmin
        ? 'max-w-3xl p-6'
        : ''}"
>
    <section
        class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white dark:bg-[#5C3A1B]"
    >
        <div class="flex items-start justify-between gap-3">
            <div>
                <h1 class="text-lg leading-7 font-medium text-white">
                    Riwayat absensi &amp; kunjungan
                </h1>
                <p class="mt-0.5 text-xs text-white/80">
                    {monthLabel(month)}
                </p>
            </div>
            <span
                class="rounded-full border border-white/15 bg-white/10 px-2.5 py-0.5 text-xs font-medium tabular-nums text-white/90"
            >
                {resolvedAttendanceLogs.length + resolvedSalesVisits.length} catatan
            </span>
        </div>

        <div
            class="mt-4 grid grid-cols-3 gap-2 rounded-2xl bg-black/15 p-3 text-center"
        >
            <div>
                <p class="text-[11px] text-white/70">Lengkap</p>
                <p
                    class="mt-1 text-base leading-none font-medium tabular-nums text-emerald-200"
                >
                    {summaryStats.complete}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Perlu cek</p>
                <p
                    class="mt-1 text-base leading-none font-medium tabular-nums text-amber-200"
                >
                    {summaryStats.attention}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Cuti / Izin</p>
                <p
                    class="mt-1 text-base leading-none font-medium tabular-nums text-sky-200"
                >
                    {summaryStats.leave}
                </p>
            </div>
        </div>

        <div
            class="mt-4 flex items-center justify-between gap-2 rounded-xl bg-white/10 p-1"
        >
            <Button
                type="button"
                size="icon"
                variant="ghost"
                class="size-11 cursor-pointer rounded-[10px] text-white hover:bg-white/15 hover:text-white active:scale-95"
                aria-label="Bulan sebelumnya"
                onclick={() => shiftMonth(-1)}
            >
                <ChevronLeft class="size-4" strokeWidth={1.5} />
            </Button>
            <span class="text-sm font-medium text-white">
                {monthLabel(month)}
            </span>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                class="size-11 cursor-pointer rounded-[10px] text-white hover:bg-white/15 hover:text-white active:scale-95 disabled:opacity-40"
                disabled={!canGoNextMonth}
                aria-label="Bulan berikutnya"
                onclick={() => shiftMonth(1)}
            >
                <ChevronRight class="size-4" strokeWidth={1.5} />
            </Button>
        </div>
    </section>

    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="grid grid-cols-7 gap-1.5 text-center">
            {#each weekdayLabels as label (label)}
                <div
                    class="pb-1 text-[11px] font-medium text-muted-foreground"
                >
                    {label}
                </div>
            {/each}

            {#each calendarCells as cell (cell.key)}
                {#if cell.kind === 'empty'}
                    <div class="h-11" aria-hidden="true"></div>
                {:else}
                    {@const isSelected = cell.item.date === selectedDate}
                    {@const isToday =
                        cell.item.date === todayDate.slice(0, 10)}
                    {@const visitCount =
                        visitsCountByDate[cell.item.date] ?? 0}
                    <button
                        type="button"
                        class="relative flex h-11 cursor-pointer flex-col items-center justify-center rounded-xl border text-xs font-medium tabular-nums transition-all active:scale-95 {calendarCellClass(
                            cell.item.tone,
                        )} {isSelected
                            ? 'ring-2 ring-primary ring-offset-1 ring-offset-card'
                            : ''}"
                        aria-label={`${formatFullDate(cell.item.date)} - ${cell.item.label}`}
                        aria-pressed={isSelected}
                        onclick={() => {
                            selectedDate = cell.item.date;
                        }}
                    >
                        <span class={isToday ? 'underline decoration-2' : ''}>
                            {cell.dayNumber}
                        </span>
                        {#if visitCount > 0}
                            <span
                                class="mt-0.5 h-1 w-1 rounded-full bg-current opacity-70"
                                title={`${visitCount} kunjungan`}
                            ></span>
                        {/if}
                    </button>
                {/if}
            {/each}
        </div>

        <div
            class="mt-4 flex flex-wrap items-center gap-x-3 gap-y-1.5 border-t border-border pt-3 text-[11px] text-muted-foreground"
        >
            {#each calendarLegend as entry (entry.tone)}
                <span class="inline-flex items-center gap-1.5">
                    <span class="size-2.5 rounded-full {entry.dot}"></span>
                    {entry.text}
                </span>
            {/each}
        </div>
    </section>

    <section class="space-y-3 rounded-2xl border border-border bg-card p-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 class="text-sm font-medium text-foreground">
                    {formatFullDate(selectedDate)}
                </h2>
                <p class="mt-0.5 text-xs tabular-nums text-muted-foreground">
                    {formatDate(selectedDate)}
                </p>
            </div>
            {#if selectedCalendarDay}
                <span class={calendarToneBadge(selectedCalendarDay.tone)}>
                    {selectedCalendarDay.label}
                </span>
            {/if}
        </div>

        {#if selectedCalendarDay?.pending_request_id}
            <div
                class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
            >
                Pengajuan absensi tanggal ini sedang menunggu persetujuan HR.
            </div>
        {/if}

        {#if quickRequestUrl}
            {#key quickRequestUrl}
                <Link
                    href={quickRequestUrl}
                    class="flex h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-primary px-4 text-xs font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
                >
                    <Plus class="size-4" strokeWidth={1.5} />
                    <span>Ajukan Absensi</span>
                </Link>
            {/key}
        {/if}

        {#if selectedAttendanceLogs.length === 0 && selectedSalesVisits.length === 0}
            <div
                class="rounded-xl border border-dashed border-border bg-background p-5 text-center"
            >
                <CalendarCheck
                    class="mx-auto size-5 text-muted-foreground"
                    strokeWidth={1.5}
                />
                <p class="mt-2 text-xs font-medium text-foreground">
                    Belum ada catatan absensi atau kunjungan
                </p>
                <p class="mt-0.5 text-[11px] text-muted-foreground">
                    {selectedCalendarDay?.label ??
                        'Tidak ada aktivitas pada tanggal ini.'}
                </p>
            </div>
        {:else}
            {#if selectedAttendanceLogs.length > 0}
                <div class="space-y-3">
                    {#each selectedAttendanceLogs as item (item.id)}
                        {@const clockInMeta = verificationMeta(
                            item.clock_in_status,
                        )}
                        {@const clockOutMeta = verificationMeta(
                            item.clock_out_status,
                        )}
                        <article
                            class="rounded-xl border border-border bg-background p-3.5"
                        >
                            <div
                                class="flex items-start justify-between gap-2"
                            >
                                <div>
                                    <p
                                        class="text-sm font-medium text-foreground"
                                    >
                                        Shift {item.shift}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs tabular-nums text-muted-foreground"
                                    >
                                        Percobaan #{item.attempt_no}
                                    </p>
                                </div>
                                <div
                                    class="flex flex-wrap items-center justify-end gap-1.5"
                                >
                                    <span class={`${badgeBase} ${toneNeutral}`}>
                                        Absensi
                                    </span>
                                    {#if item.source === 'MANUAL_HR'}
                                        <span
                                            class={`${badgeBase} ${toneInfo}`}
                                        >
                                            Input manual HR
                                        </span>
                                    {/if}
                                </div>
                            </div>

                            <div class="mt-3 grid grid-cols-2 gap-2.5">
                                <div
                                    class="rounded-xl border border-border bg-card p-3"
                                >
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Masuk
                                    </p>
                                    <div
                                        class="mt-1 flex flex-wrap items-center gap-1.5"
                                    >
                                        <span
                                            class="text-sm font-medium tabular-nums text-foreground"
                                        >
                                            {item.clock_in_at ?? '-'}
                                        </span>
                                        <span class={clockInMeta.className}>
                                            {clockInMeta.label}
                                        </span>
                                    </div>
                                </div>
                                <div
                                    class="rounded-xl border border-border bg-card p-3"
                                >
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Pulang
                                    </p>
                                    <div
                                        class="mt-1 flex flex-wrap items-center gap-1.5"
                                    >
                                        <span
                                            class="text-sm font-medium tabular-nums text-foreground"
                                        >
                                            {item.clock_out_at ?? '-'}
                                        </span>
                                        {#if item.clock_out_status}
                                            <span
                                                class={clockOutMeta.className}
                                            >
                                                {clockOutMeta.label}
                                            </span>
                                        {/if}
                                    </div>
                                </div>
                            </div>

                            {#if item.late_minutes > 0 || item.early_leave_minutes > 0}
                                <div class="mt-2.5 flex flex-wrap gap-1.5">
                                    {#if item.late_minutes > 0}
                                        <span
                                            class={`${badgeBase} ${toneWarning}`}
                                        >
                                            Terlambat {item.late_minutes} menit
                                        </span>
                                    {/if}
                                    {#if item.early_leave_minutes > 0}
                                        <span
                                            class={`${badgeBase} ${toneWarning}`}
                                        >
                                            Pulang awal
                                            {item.early_leave_minutes} menit
                                        </span>
                                    {/if}
                                </div>
                            {/if}

                            {#if item.clock_in_flags.length > 0 || item.clock_out_flags.length > 0}
                                {@const uniqueFlags = Array.from(new Set([...item.clock_in_flags, ...item.clock_out_flags]))}
                                <div class="mt-2.5 flex flex-wrap gap-1.5">
                                    {#each uniqueFlags as flag (flag)}
                                        {@const hint = getStatusHint(flag)}
                                        <span class={flagBadge(flag)}>
                                            <span>{flagLabel(flag)}</span>
                                            {#if hint}
                                                <InfoTooltip text={hint} label="Info {flagLabel(flag)}" />
                                            {/if}
                                        </span>
                                    {/each}
                                </div>
                            {/if}

                            {#if item.clock_in_reject_reason || item.clock_out_reject_reason}
                                <div
                                    class="mt-2.5 space-y-1 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                                >
                                    {#if item.clock_in_reject_reason}
                                        <p>
                                            Masuk ditolak:
                                            {item.clock_in_reject_reason}
                                        </p>
                                    {/if}
                                    {#if item.clock_out_reject_reason}
                                        <p>
                                            Pulang ditolak:
                                            {item.clock_out_reject_reason}
                                        </p>
                                    {/if}
                                </div>
                            {/if}

                            {#if item.clock_in_notes || item.clock_out_notes}
                                <div
                                    class="mt-2.5 space-y-0.5 text-xs text-muted-foreground"
                                >
                                    {#if item.clock_in_notes}
                                        <p>
                                            Catatan masuk: {item.clock_in_notes}
                                        </p>
                                    {/if}
                                    {#if item.clock_out_notes}
                                        <p>
                                            Catatan pulang:
                                            {item.clock_out_notes}
                                        </p>
                                    {/if}
                                </div>
                            {/if}

                            {#if item.clock_in_at || item.clock_out_at || item.clock_in_photo_url || item.clock_out_photo_url || item.clock_in_photo_notice || item.clock_out_photo_notice}
                                <div
                                    class="mt-3 flex items-end gap-3 border-t border-border pt-3"
                                >
                                    {#if item.clock_in_at || item.clock_in_photo_url || item.clock_in_photo_notice}
                                        <div class="space-y-1">
                                            <p
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                Foto masuk
                                            </p>
                                            {@render photo(
                                                item.clock_in_photo_url,
                                                item.clock_in_photo_notice,
                                                'Foto Clock-In',
                                            )}
                                        </div>
                                    {/if}
                                    {#if item.clock_out_at || item.clock_out_photo_url || item.clock_out_photo_notice}
                                        <div class="space-y-1">
                                            <p
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                Foto pulang
                                            </p>
                                            {@render photo(
                                                item.clock_out_photo_url,
                                                item.clock_out_photo_notice,
                                                'Foto Clock-Out',
                                            )}
                                        </div>
                                    {/if}
                                </div>
                            {/if}
                        </article>
                    {/each}
                </div>
            {/if}

            {#if selectedSalesVisits.length > 0}
                <div class="space-y-2.5">
                    <h3 class="text-xs font-medium text-muted-foreground">
                        Kunjungan ({selectedSalesVisits.length})
                    </h3>
                    {#each selectedSalesVisits as visit (visit.id)}
                        {@const visitMeta = visitStatusMeta(visit.visit_status)}
                        {@const verification = verificationMeta(
                            visit.verification_status,
                        )}
                        {@const categories = visitCategoriesOf(visit)}
                        {@const visitStatusHint = getStatusHint(visit.visit_status)}
                        {@const visitRadiusHint = !visit.is_within_radius
                            ? getStatusHint('OUT_OF_RADIUS')
                            : null}
                        <article
                            class="rounded-xl border border-border bg-background p-3.5"
                        >
                            <div
                                class="flex items-start justify-between gap-2.5"
                            >
                                <div class="min-w-0">
                                    <p
                                        class="truncate text-sm font-medium text-foreground"
                                    >
                                        {visit.outlet_name}
                                    </p>
                                    <p
                                        class="mt-0.5 text-xs text-muted-foreground"
                                    >
                                        {visit.outlet_code ?? 'Toko'}
                                    </p>
                                    {#if categories.length > 0}
                                        <div class="mt-2 flex flex-wrap gap-1.5">
                                            {#each categories as cat (cat)}
                                                <span class={`${badgeBase} ${toneInfo}`}>
                                                    {cat}
                                                </span>
                                            {/each}
                                        </div>
                                    {/if}
                                </div>
                                <div
                                    class="flex shrink-0 flex-col items-end gap-1"
                                >
                                    <span class={visitMeta.className}>
                                        <span>{visitMeta.label}</span>
                                        {#if visitStatusHint}
                                            <InfoTooltip text={visitStatusHint} label="Info {visitMeta.label}" />
                                        {/if}
                                    </span>
                                    <span class={verification.className}>
                                        {verification.label}
                                    </span>
                                    <span
                                        class="{badgeBase} {visit.is_within_radius
                                            ? toneSuccess
                                            : toneWarning}"
                                    >
                                        <span>{visit.radius_label}</span>
                                        {#if visitRadiusHint}
                                            <InfoTooltip text={visitRadiusHint} label="Info {visit.radius_label}" />
                                        {/if}
                                    </span>
                                </div>
                            </div>

                            <div class="mt-3 grid grid-cols-2 gap-2.5">
                                <div
                                    class="rounded-xl border border-border bg-card p-3"
                                >
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Visit In
                                    </p>
                                    <p
                                        class="mt-1 text-sm font-medium tabular-nums text-foreground"
                                    >
                                        {visit.visit_in_at ?? '-'}
                                    </p>
                                </div>
                                <div
                                    class="rounded-xl border border-border bg-card p-3"
                                >
                                    <p
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Visit Out
                                    </p>
                                    <p
                                        class="mt-1 text-sm font-medium tabular-nums text-foreground"
                                    >
                                        {visit.visit_out_at ?? '-'}
                                    </p>
                                </div>
                            </div>
                        </article>
                    {/each}
                </div>
            {/if}
        {/if}
    </section>
</div>
