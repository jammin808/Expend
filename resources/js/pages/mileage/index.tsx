import { ResponsiveSheet, SheetBody, SheetFooter } from '@/components/calendar-pick/responsive-sheet';
import { askFirst } from '@/components/confirm-sheet';
import { NativeSelect } from '@/components/native-select';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { day, londonToday, money } from '@/lib/format';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Lock, Pencil, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Trip {
    id: number;
    trip_on: string;
    vehicle: string;
    vehicle_id: number;
    job: { id: number; title: string } | null;
    from_place: string;
    to_place: string;
    miles: string;
    purpose: string | null;
    claim_pence: number;
    note: string;
    /** Business or personal as you said; null is as before (counted, shown as Business). */
    decision: 'business' | 'personal' | null;
}

type JobOption = { id: number; title: string; starts_on: string; location: string | null };

interface Vehicle {
    id: number;
    name: string;
    type: string;
    method: string;
}

interface Props {
    year: string;
    years: string[];
    locked: boolean;
    rates: { car_van_first: number; car_van_after: number; threshold_miles: number; motorcycle: number } | null;
    trips: Trip[];
    total_pence: number;
    total_miles: string;
    vehicles: Vehicle[];
    jobs: JobOption[];
    fromJobs: {
        job_id: number;
        title: string;
        starts_on: string;
        ends_on: string;
        venue: string | null;
        postcode: string;
        one_way: number;
        trips: number;
        miles: number;
        trip_dates: string[];
        why: string;
    }[];
    /** Jobs this year you said you didn't drive to: never offered for mileage until you put them back */
    notDriven: { job_id: number; title: string; starts_on: string; postcode: string | null }[];
    homePostcode: string | null;
}

/** The vehicle trips from jobs go on unless you pick another: a car or van at the flat rate, as most job trips are. */
function defaultVehicle(vehicles: Vehicle[]): Vehicle | undefined {
    return vehicles.find((v) => v.type === 'car_van' && v.method === 'simplified') ?? vehicles.find((v) => v.method === 'simplified') ?? vehicles[0];
}

export default function Mileage({
    year,
    years,
    locked,
    rates,
    trips,
    total_pence,
    total_miles,
    vehicles,
    jobs,
    fromJobs,
    notDriven,
    homePostcode,
}: Props) {
    // Jobs you unticked. Everything else on the list is ticked, so switching tax year or adding trips never leaves
    // ticks or counts from another list behind.
    const [skipped, setSkipped] = useState<number[]>([]);
    const chosen = fromJobs.filter((p) => !skipped.includes(p.job_id));
    const [jobVehicleId, setJobVehicleId] = useState<string>(() => String(defaultVehicle(vehicles)?.id ?? ''));
    const jobVehicle = vehicles.find((v) => String(v.id) === jobVehicleId) ?? defaultVehicle(vehicles);
    const trip = useForm({
        vehicle_id: vehicles[0]?.id ? String(vehicles[0].id) : '',
        work_job_id: '',
        trip_on: londonToday(),
        from_place: 'Home',
        to_place: '',
        miles: '',
        return_trip: true as boolean,
        purpose: '',
    });
    const vehicle = useForm({ name: '', type: 'car_van', method: 'simplified' });
    const [editing, setEditing] = useState<Trip | null>(null);
    const decide = (t: Trip, decision: 'business' | 'personal') => router.post(`/mileage/${t.id}/decide`, { decision }, { preserveScroll: true });

    return (
        <AppLayout breadcrumbs={[{ title: 'Mileage', href: '/mileage' }]}>
            <Head title="Mileage" />
            <div className="mx-auto w-full max-w-5xl space-y-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Mileage</h1>
                        <p className="text-muted-foreground text-sm">
                            Business miles at HMRC's flat rate count as a travel expense, linked to the job like a train or taxi fare.
                            {rates &&
                                ` ${year}: ${rates.car_van_first}p a mile for the first ${rates.threshold_miles.toLocaleString()}, then ${rates.car_van_after}p.`}
                        </p>
                    </div>
                    <NativeSelect
                        className="w-32"
                        value={year}
                        onChange={(e) => router.get('/mileage', { year: e.target.value }, { preserveState: true })}
                        aria-label="Tax year"
                    >
                        {[...new Set([year, ...years])].map((y) => (
                            <option key={y}>{y}</option>
                        ))}
                    </NativeSelect>
                </div>

                {locked && (
                    <p className="flex items-center gap-2 rounded-xl border p-3 text-sm">
                        <Lock className="size-4 shrink-0" />
                        <span>
                            {year} is locked, so its trips can’t be added, changed or removed.{' '}
                            <Link href={`/years/${year}`} className="underline">
                                Unlock it on the {year} page
                            </Link>{' '}
                            if you need to change them.
                        </span>
                    </p>
                )}

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="rounded-xl border p-4">
                        <p className="text-muted-foreground text-sm">Business miles in {year}</p>
                        <p className="text-xl font-semibold tabular-nums">{Number(total_miles).toLocaleString()}</p>
                    </div>
                    <div className="rounded-xl border p-4">
                        <p className="text-muted-foreground text-sm">Mileage claim</p>
                        <p className="text-xl font-semibold tabular-nums">{money(total_pence)}</p>
                    </div>
                </div>

                {fromJobs.length > 0 && jobVehicle && (
                    <section className="space-y-2 rounded-xl border border-sky-300 bg-sky-50/50 p-4 dark:border-sky-800 dark:bg-sky-950/20">
                        <h2 className="font-semibold">Add trips for the jobs you drove to</h2>
                        <p className="text-muted-foreground text-sm">
                            From home ({homePostcode}) to each venue and back. Distances are estimated from the postcodes (straight line × 1.25 for
                            roads): correct any that differ. Jobs you reached by train, plane, coach or hire car (claim the hire and its fuel
                            instead), jobs that already have mileage, and jobs whose last day is still to come aren’t listed.
                        </p>
                        <ul className="bg-background divide-y rounded-lg border text-sm">
                            {fromJobs.map((p) => (
                                <li key={p.job_id}>
                                    <label className="flex items-center gap-3 p-2">
                                        <input
                                            type="checkbox"
                                            className="size-4"
                                            checked={!skipped.includes(p.job_id)}
                                            onChange={(e) =>
                                                setSkipped(e.target.checked ? skipped.filter((id) => id !== p.job_id) : [...skipped, p.job_id])
                                            }
                                        />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate">{p.title}</span>
                                            <span className="text-muted-foreground text-xs">
                                                {day(p.starts_on)} · {p.venue ?? p.postcode} · {p.why}
                                            </span>
                                        </span>
                                        <span className="tabular-nums">{p.miles} mi</span>
                                        <button
                                            type="button"
                                            className="text-muted-foreground hover:text-foreground inline-flex min-h-10 items-center text-xs underline underline-offset-2 md:min-h-0"
                                            title="Not offered again until you put it back"
                                            onClick={(e) => {
                                                e.preventDefault();
                                                router.post('/mileage/not-driven', { job_id: p.job_id }, { preserveScroll: true });
                                            }}
                                        >
                                            Didn’t drive
                                        </button>
                                    </label>
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap items-center gap-2">
                            <Label htmlFor="job-trips-vehicle" className="text-sm">
                                Vehicle
                            </Label>
                            <NativeSelect
                                id="job-trips-vehicle"
                                className="w-auto"
                                value={String(jobVehicle.id)}
                                onChange={(e) => setJobVehicleId(e.target.value)}
                            >
                                {vehicles.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name}
                                        {v.method === 'actual' ? ' (actual costs)' : ''}
                                    </option>
                                ))}
                            </NativeSelect>
                            <Button
                                disabled={chosen.length === 0}
                                onClick={() =>
                                    router.post(
                                        '/mileage/from-jobs',
                                        { year, vehicle_id: jobVehicle.id, job_ids: chosen.map((p) => p.job_id) },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Add {chosen.length} {chosen.length === 1 ? 'job’s' : 'jobs’'} trips (
                                {chosen.reduce((t, p) => t + p.miles, 0).toFixed(1)} miles)
                            </Button>
                        </div>
                        {jobVehicle.method === 'actual' && (
                            <p className="text-muted-foreground text-sm">
                                {jobVehicle.name} uses actual costs, so these trips record your business miles but don’t add a mileage claim.
                            </p>
                        )}
                    </section>
                )}
                {notDriven.length > 0 && (
                    <section className="space-y-2 rounded-xl border p-4">
                        <h2 className="text-sm font-semibold">Jobs you didn’t drive to</h2>
                        <p className="text-muted-foreground text-sm">Not offered for mileage. Put one back if you did drive.</p>
                        <ul className="divide-y rounded-lg border text-sm">
                            {notDriven.map((j) => (
                                <li key={j.job_id} className="flex items-center justify-between gap-3 p-2">
                                    <span className="min-w-0 flex-1 truncate">
                                        {j.title} <span className="text-muted-foreground text-xs">· {day(j.starts_on)}</span>
                                    </span>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => router.post(`/mileage/not-driven/${j.job_id}/undo`, {}, { preserveScroll: true })}
                                    >
                                        Put back
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                {!homePostcode && (
                    <p className="text-muted-foreground text-sm">Add your home postcode in Settings › Ledger to add trips for your jobs in one go.</p>
                )}

                {vehicles.length === 0 ? (
                    <form
                        className="grid gap-2 rounded-xl border p-4 sm:grid-cols-[1fr_10rem_14rem_auto]"
                        onSubmit={(e) => {
                            e.preventDefault();
                            vehicle.post('/vehicles', { preserveScroll: true });
                        }}
                    >
                        <Input
                            placeholder="Vehicle name, e.g. My car"
                            value={vehicle.data.name}
                            onChange={(e) => vehicle.setData('name', e.target.value)}
                        />
                        <NativeSelect value={vehicle.data.type} onChange={(e) => vehicle.setData('type', e.target.value)}>
                            <option value="car_van">Car or van</option>
                            <option value="motorcycle">Motorcycle</option>
                        </NativeSelect>
                        <NativeSelect value={vehicle.data.method} onChange={(e) => vehicle.setData('method', e.target.value)}>
                            <option value="simplified">Flat-rate mileage</option>
                            <option value="actual">Actual costs (no mileage claim)</option>
                        </NativeSelect>
                        <Button>Add vehicle</Button>
                    </form>
                ) : (
                    <form
                        className="grid gap-3 rounded-xl border p-4 sm:grid-cols-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            trip.post('/mileage', {
                                preserveScroll: true,
                                onSuccess: () => trip.reset('to_place', 'miles', 'purpose', 'work_job_id'),
                            });
                        }}
                    >
                        <div className="space-y-1.5">
                            <Label>Date</Label>
                            <Input type="date" value={trip.data.trip_on} onChange={(e) => trip.setData('trip_on', e.target.value)} />
                        </div>
                        <div className="space-y-1.5">
                            <Label>From</Label>
                            <Input value={trip.data.from_place} onChange={(e) => trip.setData('from_place', e.target.value)} />
                        </div>
                        <div className="space-y-1.5">
                            <Label>To</Label>
                            <Input value={trip.data.to_place} onChange={(e) => trip.setData('to_place', e.target.value)} />
                        </div>
                        <div className="space-y-1.5">
                            <Label>Miles (one way)</Label>
                            <Input inputMode="decimal" value={trip.data.miles} onChange={(e) => trip.setData('miles', e.target.value)} />
                        </div>
                        <div className="space-y-1.5 sm:col-span-2">
                            <Label>Job</Label>
                            <NativeSelect
                                value={trip.data.work_job_id}
                                onChange={(e) => {
                                    const job = jobs.find((j) => String(j.id) === e.target.value);
                                    trip.setData((d) => ({
                                        ...d,
                                        work_job_id: e.target.value,
                                        to_place: d.to_place || job?.location || '',
                                        trip_on: job?.starts_on ?? d.trip_on,
                                    }));
                                }}
                            >
                                <option value="">General business (no job)</option>
                                {jobs.map((j) => (
                                    <option key={j.id} value={j.id}>
                                        {j.title} · {j.starts_on}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="space-y-1.5">
                            <Label>Vehicle</Label>
                            <NativeSelect value={trip.data.vehicle_id} onChange={(e) => trip.setData('vehicle_id', e.target.value)}>
                                {vehicles.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name}
                                        {v.method === 'actual' ? ' (actual costs)' : ''}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <label className="flex min-h-10 items-center gap-2 self-end pb-2 text-sm md:min-h-0">
                            <Checkbox checked={trip.data.return_trip} onCheckedChange={(v) => trip.setData('return_trip', !!v)} />
                            Return trip (doubles the miles)
                        </label>
                        <div className="sm:col-span-4">
                            <Button disabled={trip.processing}>Add trip</Button>
                            {Object.values(trip.errors).map((e) => (
                                <p key={e} className="mt-2 text-sm text-rose-600">
                                    {e}
                                </p>
                            ))}
                        </div>
                    </form>
                )}

                <ul className="divide-y rounded-xl border text-sm">
                    {trips.map((t) => {
                        const personal = t.decision === 'personal';
                        return (
                            <li key={t.id} className="flex flex-wrap items-center justify-between gap-3 p-3">
                                <span className="min-w-0">
                                    <span className="block">
                                        {t.from_place} → {t.to_place} · {t.miles} miles
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {day(t.trip_on)} · {t.vehicle} · {t.job ? t.job.title : personal ? 'No job' : 'General business'}
                                        {personal ? '' : ` · ${t.note}`}
                                    </span>
                                    <span
                                        className={
                                            personal ? 'block text-xs font-medium text-amber-700 dark:text-amber-400' : 'block text-xs font-medium'
                                        }
                                    >
                                        {personal
                                            ? t.job
                                                ? `Personal: not counted in your mileage claim, but it’s on ${t.job.title}.`
                                                : 'Personal: not counted in your mileage claim.'
                                            : t.job
                                              ? `Business: it’s on ${t.job.title}.`
                                              : 'Business'}
                                    </span>
                                </span>
                                <span className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium tabular-nums">{money(t.claim_pence)}</span>
                                    {!locked && (
                                        <>
                                            <Button variant="outline" className="h-11" onClick={() => decide(t, personal ? 'business' : 'personal')}>
                                                {personal ? 'Mark business' : 'Mark personal'}
                                            </Button>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                className="size-11"
                                                aria-label="Change trip"
                                                onClick={() => setEditing(t)}
                                            >
                                                <Pencil />
                                            </Button>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                className="size-11"
                                                aria-label="Remove trip"
                                                onClick={() =>
                                                    askFirst({
                                                        title: 'Remove this trip?',
                                                        description: `${t.from_place} → ${t.to_place}, ${day(t.trip_on)}: up to ${money(t.claim_pence)} comes off your mileage.`,
                                                        confirm: 'Remove trip',
                                                        destructive: true,
                                                        send: (_, on) => router.delete(`/mileage/${t.id}`, { preserveScroll: true, ...on }),
                                                    })
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </>
                                    )}
                                </span>
                            </li>
                        );
                    })}
                    {trips.length === 0 && <li className="text-muted-foreground p-4">No trips in {year} yet.</li>}
                </ul>
            </div>
            <TripSheet trip={editing} onClose={() => setEditing(null)} jobs={jobs} vehicles={vehicles} />
        </AppLayout>
    );
}

/**
 * Change a trip: its date, places, miles, vehicle and job. Putting it on a job makes it a business trip (your rule: a
 * cost on a job is a business expense); taking it off puts it back as it was before, unless you changed it since.
 */
function TripSheet({ trip, onClose, jobs, vehicles }: { trip: Trip | null; onClose: () => void; jobs: JobOption[]; vehicles: Vehicle[] }) {
    const form = useForm({
        vehicle_id: '',
        work_job_id: '',
        trip_on: '',
        from_place: '',
        to_place: '',
        miles: '',
        purpose: '',
        return_trip: false as boolean,
    });
    useEffect(() => {
        if (!trip) return;
        form.setData({
            vehicle_id: String(trip.vehicle_id),
            work_job_id: trip.job ? String(trip.job.id) : '',
            trip_on: trip.trip_on,
            from_place: trip.from_place,
            to_place: trip.to_place,
            miles: trip.miles,
            purpose: trip.purpose ?? '',
            return_trip: false,
        });
        form.clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [trip]);
    // The trip's own job is offered even when it's older than the jobs listed.
    const options =
        trip?.job && !jobs.some((j) => j.id === trip.job?.id) ? [{ ...trip.job, starts_on: trip.trip_on, location: null }, ...jobs] : jobs;

    return (
        <ResponsiveSheet open={trip !== null} onOpenChange={(o) => !o && onClose()} title="Change this trip">
            <SheetBody className="space-y-3">
                <div className="space-y-1.5">
                    <Label htmlFor="trip-job">Job</Label>
                    <NativeSelect
                        id="trip-job"
                        className="h-11"
                        value={form.data.work_job_id}
                        onChange={(e) => form.setData('work_job_id', e.target.value)}
                    >
                        <option value="">No job</option>
                        {options.map((j) => (
                            <option key={j.id} value={j.id}>
                                {j.title} · {j.starts_on}
                            </option>
                        ))}
                    </NativeSelect>
                    <p className="text-muted-foreground text-xs">
                        Put on a job, it’s a business trip. Taken off again, it goes back to how it was before you put it on (one added on the job
                        stays business). One you marked personal stays personal.
                    </p>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-date">Date</Label>
                        <Input
                            id="trip-date"
                            type="date"
                            className="h-11"
                            value={form.data.trip_on}
                            onChange={(e) => form.setData('trip_on', e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-miles">Miles (the whole trip)</Label>
                        <Input
                            id="trip-miles"
                            inputMode="decimal"
                            className="h-11"
                            value={form.data.miles}
                            onChange={(e) => form.setData('miles', e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-from">From</Label>
                        <Input
                            id="trip-from"
                            className="h-11"
                            value={form.data.from_place}
                            onChange={(e) => form.setData('from_place', e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-to">To</Label>
                        <Input id="trip-to" className="h-11" value={form.data.to_place} onChange={(e) => form.setData('to_place', e.target.value)} />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-vehicle">Vehicle</Label>
                        <NativeSelect
                            id="trip-vehicle"
                            className="h-11"
                            value={form.data.vehicle_id}
                            onChange={(e) => form.setData('vehicle_id', e.target.value)}
                        >
                            {vehicles.map((v) => (
                                <option key={v.id} value={v.id}>
                                    {v.name}
                                    {v.method === 'actual' ? ' (actual costs)' : ''}
                                </option>
                            ))}
                        </NativeSelect>
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="trip-purpose">What it was for</Label>
                        <Input
                            id="trip-purpose"
                            className="h-11"
                            value={form.data.purpose}
                            onChange={(e) => form.setData('purpose', e.target.value)}
                        />
                    </div>
                </div>
                {Object.values(form.errors).map((e) => (
                    <p key={e} className="text-sm text-rose-700 dark:text-rose-400" role="alert">
                        {e}
                    </p>
                ))}
            </SheetBody>
            <SheetFooter className="flex gap-2">
                <Button
                    className="h-11 flex-1"
                    disabled={form.processing || !trip}
                    onClick={() => trip && form.patch(`/mileage/${trip.id}`, { preserveScroll: true, onSuccess: () => onClose() })}
                >
                    Save
                </Button>
                <Button variant="ghost" className="h-11" onClick={onClose}>
                    Cancel
                </Button>
            </SheetFooter>
        </ResponsiveSheet>
    );
}
