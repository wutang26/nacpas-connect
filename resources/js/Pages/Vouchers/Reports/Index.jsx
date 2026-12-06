
import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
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

export default function Index({
    redemptions,
    statistics = {},
    filters = {},
    sites = [],
}) {
    const [form, setForm] = useState({
        date_from: filters.date_from || '',
        date_to: filters.date_to || '',
        site_id: filters.site_id || '',
    });

    const [processing, setProcessing] = useState(false);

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
                    description="Track voucher inventory, agent purchases, customer redemptions and sales activity."
                />

                {/* REPORT FILTERS */}
                <section className="v-panel">
                    <div className="v-panel-head">
                        <div>
                            <h2>Report Filters</h2>
                            <p>Select a reporting period and site.</p>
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
                                    <option value="">All Accessible Sites</option>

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
                        </div>
                    </form>
                </section>

                {/* VOUCHER INVENTORY AND ACTIVITY */}
                <section>
                    <div className="v-section-heading">
                        <h2>Voucher Overview</h2>
                        <p>Current inventory and activity for the selected period.</p>
                    </div>

                    <Stats items={statItems} />
                </section>

                {/* REVENUE SUMMARY */}
                <div className="v-card-grid">
                    <div className="v-card">
                        <p>Wholesale Revenue</p>

                        <h3>
                            {money(statistics.wholesale_revenue ?? 0)}
                        </h3>

                        <p>
                            Thamani ya manunuzi ya agents yaliyolipiwa
                            ndani ya kipindi kilichochaguliwa.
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
                            Thamani ya retail ya vouchers zilizotumika
                            ndani ya kipindi hicho. Hii si faida halisi.
                        </p>
                    </div>
                </div>

                {/* REDEMPTION REPORT */}
                <section className="v-panel">
                    <div className="v-panel-head">
                        <div>
                            <h2>Voucher Redemptions</h2>
                            <p>
                                Customer usage, package details and agent attribution.
                            </p>
                        </div>

                        <span className="v-muted">
                            {redemptions?.total ?? 0} redemptions
                        </span>
                    </div>

                    <div className="v-table-wrap">
                        <table className="v-table">
                            <thead>
                                <tr>
                                    <th>Redeemed At</th>
                                    <th>Site</th>
                                    <th>Package</th>
                                    <th>Agent</th>
                                    <th>Customer</th>
                                    <th>Phone</th>
                                    <th>Device MAC</th>
                                </tr>
                            </thead>

                            <tbody>
                                {redemptions?.data?.length > 0 ? (
                                    redemptions.data.map((redemption) => (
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
                                        <td colSpan="7">
                                            <Empty>
                                                No redemptions found for the selected filters.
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
