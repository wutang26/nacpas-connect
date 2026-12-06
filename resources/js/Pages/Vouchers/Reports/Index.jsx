
import { useEffect, useMemo, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    Breadcrumb,
    Heading,
    Stats,
    Pager,
    Empty,
    money,
    date,
} from '../VoucherUI';
import '../Vouchers.css';

const localDateString = (value) => {
    const year = value.getFullYear();
    const month = String(value.getMonth() + 1).padStart(2, '0');
    const day = String(value.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
};

const getPeriodDates = (period) => {
    const today = new Date();
    const todayString = localDateString(today);

    if (period === 'today') {
        return {
            date_from: todayString,
            date_to: todayString,
        };
    }

    if (period === 'week') {
        const monday = new Date(today);
        const day = monday.getDay();

        monday.setDate(
            monday.getDate() - (day === 0 ? 6 : day - 1)
        );

        return {
            date_from: localDateString(monday),
            date_to: todayString,
        };
    }

    const firstDay = new Date(
        today.getFullYear(),
        today.getMonth(),
        1
    );

    return {
        date_from: localDateString(firstDay),
        date_to: todayString,
    };
};

export default function Index({
    redemptions,
    statistics = {},
    filters = {},
    sites = [],
}) {
    const { url = '' } = usePage();

    const isPrint = useMemo(() => {
        const query = url.split('?')[1] || '';

        return new URLSearchParams(query).get('print') === '1';
    }, [url]);

    const [form, setForm] = useState({
        date_from: filters.date_from || '',
        date_to: filters.date_to || '',
        site_id: filters.site_id || '',
    });

    const [processing, setProcessing] = useState(false);

    // Print receives a complete collection; normal view receives a paginator.
    const redemptionRows = Array.isArray(redemptions)
        ? redemptions
        : redemptions?.data || [];

    const redemptionCount = Array.isArray(redemptions)
        ? redemptions.length
        : redemptions?.total ?? 0;

    const selectedSite = sites.find(
        (site) => String(site.id) === String(form.site_id)
    );

    useEffect(() => {
        if (!isPrint) {
            return undefined;
        }

        const timer = window.setTimeout(() => {
            window.print();
        }, 700);

        return () => window.clearTimeout(timer);
    }, [isPrint]);

    const updateField = (field, value) => {
        setForm((current) => ({
            ...current,
            [field]: value,
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();

        setProcessing(true);

        router.get('/vouchers/reports', form, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setProcessing(false),
        });
    };

    const applyQuickPeriod = (period) => {
        const nextForm = {
            ...form,
            ...getPeriodDates(period),
        };

        setForm(nextForm);
        setProcessing(true);

        router.get('/vouchers/reports', nextForm, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setProcessing(false),
        });
    };

    const resetFilters = () => {
        const defaults = {
            date_from: '',
            date_to: '',
            site_id: '',
        };

        setForm(defaults);
        setProcessing(true);

        router.get('/vouchers/reports', {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => setProcessing(false),
        });
    };

    const openPrintReport = () => {
        const query = new URLSearchParams();

        if (form.date_from) {
            query.set('date_from', form.date_from);
        }

        if (form.date_to) {
            query.set('date_to', form.date_to);
        }

        if (form.site_id) {
            query.set('site_id', form.site_id);
        }

        query.set('print', '1');

        window.open(
            `/vouchers/reports?${query.toString()}`,
            '_blank',
            'noopener,noreferrer'
        );
    };

    const statItems = [
        {
            label: 'Total Vouchers',
            value: statistics.total_vouchers ?? 0,
        },
        {
            label: 'Available',
            value: statistics.available ?? 0,
        },
        {
            label: 'Assigned',
            value: statistics.assigned ?? 0,
        },
        {
            label: 'Redeemed',
            value: statistics.redeemed ?? 0,
        },
        {
            label: 'Redemptions in Period',
            value: statistics.period_redemptions ?? 0,
        },
        {
            label: 'Paid Agent Purchases',
            value: statistics.paid_purchases ?? 0,
        },
        {
            label: 'Active Agents',
            value: statistics.agents ?? 0,
        },
    ];

    // Dedicated print document: no dashboard cards, navigation or pagination.
    if (isPrint) {
        return (
            <>
                <Head title="NACPASI Voucher Redemption Report" />

                <main className="v-print-document">
                    <header className="v-print-header">
                        <div className="v-print-brand">
                            <h1>NACPASI CONNECT</h1>
                            <p>VOUCHER REDEMPTION REPORT</p>
                        </div>

                        <div className="v-print-meta">
                            <div>
                                <span>REPORTING PERIOD</span>
                                <strong>
                                    {filters.date_from || '—'} —{' '}
                                    {filters.date_to || '—'}
                                </strong>
                            </div>

                            <div>
                                <span>SITE</span>
                                <strong>
                                    {selectedSite?.name ||
                                        'All Accessible Sites'}
                                </strong>
                            </div>

                            <div>
                                <span>GENERATED ON</span>
                                <strong>
                                    {new Date().toLocaleString('en-GB')}
                                </strong>
                            </div>

                            <div>
                                <span>TOTAL REDEMPTIONS</span>
                                <strong>
                                    {redemptionCount.toLocaleString()}
                                </strong>
                            </div>
                        </div>
                    </header>

                    <section className="v-print-table-section">
                        <div className="v-print-section-heading">
                            <div>
                                <h2>Voucher Redemptions</h2>
                                <p>
                                    Detailed customer voucher redemption records
                                </p>
                            </div>
                        </div>

                        <table className="v-print-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Redeemed At</th>
                                    <th>Site</th>
                                    <th>Package</th>
                                    <th>Voucher Value (TZS)</th>
                                    <th>Agent</th>
                                    <th>Customer</th>
                                    <th>Phone</th>
                                    <th>Device MAC</th>
                                </tr>
                            </thead>

                            <tbody>
                                {redemptionRows.length > 0 ? (
                                    redemptionRows.map((redemption, index) => (
                                        <tr key={redemption.id}>
                                            <td>{index + 1}</td>
                                            <td>{date(redemption.redeemed_at)}</td>
                                            <td>{redemption.site?.name || '—'}</td>
                                            <td>{redemption.package?.name || '—'}</td>
                                            <td>
                                                {redemption.voucher?.retail_price != null
                                                    ? money(redemption.voucher.retail_price)
                                                    : '—'}
                                            </td>
                                            <td>
                                                {redemption.agent?.user?.name ||
                                                    'Direct Sale'}
                                            </td>
                                            <td>
                                                {redemption.customer?.name || '—'}
                                            </td>
                                            <td>
                                                {redemption.customer?.phone || '—'}
                                            </td>
                                            <td>
                                                {redemption.client_mac || '—'}
                                            </td>
                                        </tr>
                                    ))
                                ) : (
                                    <tr>
                                        <td colSpan="9" className="v-print-empty">
                                            No voucher redemptions found for this
                                            reporting period.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </section>

                    <footer className="v-print-footer">
                        <span>NACPASI CONNECT</span>
                        <span>Confidential Business Report</span>
                    </footer>
                </main>
            </>
        );
    }

    return (
        <AuthenticatedLayout>
            <Head title="Voucher Reports" />

            <main className="v-page">
                <Breadcrumb
                    items={[
                        { label: 'Voucher Management' },
                        { label: 'Reports' },
                    ]}
                />

                <Heading
                    title="Voucher Reports"
                    description="Monitor voucher inventory, sales performance, agent activity and customer redemptions."
                />

                <section className="v-panel v-report-filter-panel">
                    <div className="v-panel-head">
                        <div>
                            <h2>Report Filters</h2>
                            <p>
                                Choose a reporting period and location.
                            </p>
                        </div>
                    </div>

                    <div className="v-period-toolbar">
                        <span className="v-toolbar-label">
                            Quick period
                        </span>

                        <div className="v-period-buttons">
                            <button
                                type="button"
                                className="v-period-btn"
                                onClick={() => applyQuickPeriod('today')}
                                disabled={processing}
                            >
                                <span aria-hidden="true">◷</span>
                                Today
                            </button>

                            <button
                                type="button"
                                className="v-period-btn"
                                onClick={() => applyQuickPeriod('week')}
                                disabled={processing}
                            >
                                <span aria-hidden="true">▦</span>
                                This Week
                            </button>

                            <button
                                type="button"
                                className="v-period-btn"
                                onClick={() => applyQuickPeriod('month')}
                                disabled={processing}
                            >
                                <span aria-hidden="true">▣</span>
                                This Month
                            </button>
                        </div>
                    </div>

                    <form onSubmit={applyFilters}>
                        <div className="v-form-grid">
                            <div className="v-field">
                                <label htmlFor="report-date-from">
                                    Date From
                                </label>

                                <input
                                    id="report-date-from"
                                    type="date"
                                    value={form.date_from}
                                    max={form.date_to || undefined}
                                    onChange={(event) =>
                                        updateField(
                                            'date_from',
                                            event.target.value
                                        )
                                    }
                                />
                            </div>

                            <div className="v-field">
                                <label htmlFor="report-date-to">
                                    Date To
                                </label>

                                <input
                                    id="report-date-to"
                                    type="date"
                                    value={form.date_to}
                                    min={form.date_from || undefined}
                                    onChange={(event) =>
                                        updateField(
                                            'date_to',
                                            event.target.value
                                        )
                                    }
                                />
                            </div>

                            <div className="v-field">
                                <label htmlFor="report-site">
                                    Site
                                </label>

                                <select
                                    id="report-site"
                                    value={form.site_id}
                                    onChange={(event) =>
                                        updateField(
                                            'site_id',
                                            event.target.value
                                        )
                                    }
                                >
                                    <option value="">
                                        All Accessible Sites
                                    </option>

                                    {sites.map((site) => (
                                        <option
                                            key={site.id}
                                            value={site.id}
                                        >
                                            {site.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="v-actions">
                            <button
                                type="submit"
                                className="v-btn v-btn-primary"
                                disabled={processing}
                            >
                                {processing ? 'Loading...' : 'Apply Filters'}
                            </button>

                            <button
                                type="button"
                                className="v-btn v-btn-secondary"
                                onClick={resetFilters}
                                disabled={processing}
                            >
                                Reset Filters
                            </button>

                            <button
                                type="button"
                                className="v-btn v-btn-print"
                                onClick={openPrintReport}
                            >
                                <span aria-hidden="true">▤</span>
                                Print Report
                            </button>
                        </div>
                    </form>
                </section>

                <section className="v-report-overview">
                    <div className="v-section-heading">
                        <div>
                            <h2>Voucher Overview</h2>
                            <p>
                                Inventory status and activity summary.
                            </p>
                        </div>
                    </div>

                    <Stats items={statItems} />
                </section>

                <div className="v-card-grid">
                    <div className="v-card">
                        <p>Wholesale Revenue</p>

                        <h3>
                            {money(statistics.wholesale_revenue ?? 0)}
                        </h3>

                        <p>
                            Paid agent purchases within the selected
                            reporting period.
                        </p>
                    </div>

                    <div className="v-card">
                        <p>Retail Value of Redeemed Vouchers</p>

                        <h3>
                            {money(
                                statistics.redemption_retail_value ?? 0
                            )}
                        </h3>

                        <p>
                            Retail value of redeemed vouchers.
                            This is not net profit.
                        </p>
                    </div>
                </div>

                <section className="v-panel v-redemption-report">
                    <div className="v-panel-head">
                        <div>
                            <h2>Voucher Redemptions</h2>
                            <p>
                                Customer usage, package details and
                                agent attribution.
                            </p>
                        </div>

                        <span className="v-muted">
                            {redemptionCount.toLocaleString()} redemptions
                        </span>
                    </div>

                    <div className="v-table-wrap">
                        <table className="v-table">
                            <thead>
                                <tr>
                                    <th>Redeemed At</th>
                                    <th>Site</th>
                                    <th>Package</th>
                                    <th>Voucher Value (TZS)</th>
                                    <th>Agent</th>
                                    <th>Customer</th>
                                    <th>Phone</th>
                                    <th>Device MAC</th>
                                </tr>
                            </thead>

                            <tbody>
                                {redemptionRows.length > 0 ? (
                                    redemptionRows.map((redemption) => (
                                        <tr key={redemption.id}>
                                            <td>
                                                {date(redemption.redeemed_at)}
                                            </td>
                                            <td>
                                                {redemption.site?.name || '—'}
                                            </td>
                                            <td>
                                                {redemption.package?.name || '—'}
                                            </td>
                                            <td>
                                                {redemption.voucher?.retail_price != null
                                                    ? money(redemption.voucher.retail_price)
                                                    : '—'}
                                            </td>
                                            <td>
                                                {redemption.agent?.user?.name ||
                                                    'Direct Sale'}
                                            </td>
                                            <td>
                                                {redemption.customer?.name || '—'}
                                            </td>
                                            <td>
                                                {redemption.customer?.phone || '—'}
                                            </td>
                                            <td>
                                                {redemption.client_mac || '—'}
                                            </td>
                                        </tr>
                                    ))
                                ) : (
                                    <tr>
                                        <td colSpan="8">
                                            <Empty>
                                                No redemptions found for
                                                the selected filters.
                                            </Empty>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <Pager links={redemptions?.links || []} />
                </section>
            </main>
        </AuthenticatedLayout>
    );
}
