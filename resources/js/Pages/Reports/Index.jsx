
import React, { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout';
import '../Management/Management.css';
import './Reports.css';

const number = (value) =>
    Number(value || 0).toLocaleString('en-US');

const money = (amount, currency) =>
    `${currency || 'TZS'} ${Number(amount || 0).toLocaleString('en-US', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })}`;

const bytes = (value) => {
    const amount = Number(value || 0);

    if (amount >= 1024 ** 3) {
        return `${(amount / (1024 ** 3)).toFixed(2)} GB`;
    }

    if (amount >= 1024 ** 2) {
        return `${(amount / (1024 ** 2)).toFixed(2)} MB`;
    }

    if (amount >= 1024) {
        return `${(amount / 1024).toFixed(2)} KB`;
    }

    return `${number(amount)} B`;
};

function StatCard({ icon, label, value, description }) {
    return (
        <div className="management-stat report-stat">
            <div className="management-stat-icon">{icon}</div>
            <div>
                <span>{label}</span>
                <strong>{value}</strong>
                {description && <small>{description}</small>}
            </div>
        </div>
    );
}

function CurrencyTable({
    title,
    description,
    rows = [],
    amountLabel = 'Total',
}) {
    return (
        <section className="management-panel report-panel">
            <div className="management-panel-heading">
                <div>
                    <h3>{title}</h3>
                    <p>{description}</p>
                </div>

                <span className="management-count">
                    {rows.length} currencies
                </span>
            </div>

            {!rows.length ? (
                <div className="report-empty">
                    No records found for this period.
                </div>
            ) : (
                <div className="management-table-wrap">
                    <table className="management-table report-table">
                        <thead>
                            <tr>
                                <th>Currency</th>
                                <th>{amountLabel}</th>
                                <th>Records</th>
                            </tr>
                        </thead>

                        <tbody>
                            {rows.map((row, index) => (
                                <tr key={`${row.currency}-${index}`}>
                                    <td>
                                        <strong>{row.currency || 'TZS'}</strong>
                                    </td>

                                    <td className="report-amount">
                                        {money(row.total, row.currency)}
                                    </td>

                                    <td>
                                        {number(
                                            row.transactions ??
                                            row.vouchers ??
                                            row.purchases
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

export default function Index({
    filters = {},
    organizations = [],
    sites = [],
    summary = {},
    customerStats = {},
    subscriptionStats = {},
    voucherStats = {},
    sessionStats = {},
    wifiRevenue = [],
    saasRevenue = [],
    voucherRetail = [],
    voucherWholesale = [],
}) {
    const [form, setForm] = useState({
        date_from: filters.date_from || '',
        date_to: filters.date_to || '',
        organization_id: filters.organization_id || '',
        site_id: filters.site_id || '',
    });

    const update = (key, value) => {
        setForm((current) => ({
            ...current,
            [key]: value,
            ...(key === 'organization_id' ? { site_id: '' } : {}),
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();

        router.get('/reports', form, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const clearFilters = () => {
        router.get('/reports', {}, {
            preserveState: false,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Reports & Analytics" />

            <div className="management-page reports-page">
                {/* PAGE HEADING */}
                <div className="management-heading">
                    <div>
                        <h1>Reports & Analytics</h1>
                        <p>
                            Monitor revenue, customers, vouchers and WiFi activity.
                        </p>
                    </div>

                    <div className="report-period">
                        <span>REPORT PERIOD</span>
                        <strong>
                            {filters.date_from || '—'} — {filters.date_to || '—'}
                        </strong>
                    </div>
                </div>

                {/* FILTERS */}
                <section className="management-panel report-filter-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>Filter Reports</h3>
                            <p>Select a reporting period and location.</p>
                        </div>
                    </div>

                    <form
                        className="management-filters report-filters"
                        onSubmit={applyFilters}
                    >
                        <div className="management-field">
                            <label htmlFor="report-date-from">Date from</label>
                            <input
                                id="report-date-from"
                                type="date"
                                value={form.date_from}
                                onChange={(event) =>
                                    update('date_from', event.target.value)
                                }
                            />
                        </div>

                        <div className="management-field">
                            <label htmlFor="report-date-to">Date to</label>
                            <input
                                id="report-date-to"
                                type="date"
                                min={form.date_from || undefined}
                                value={form.date_to}
                                onChange={(event) =>
                                    update('date_to', event.target.value)
                                }
                            />
                        </div>

                        <div className="management-field">
                            <label htmlFor="report-organization">Organization</label>
                            <select
                                id="report-organization"
                                value={form.organization_id}
                                onChange={(event) =>
                                    update('organization_id', event.target.value)
                                }
                            >
                                <option value="">
                                    All accessible organizations
                                </option>

                                {organizations.map((organization) => (
                                    <option
                                        key={organization.id}
                                        value={organization.id}
                                    >
                                        {organization.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="management-field">
                            <label htmlFor="report-site">Site</label>
                            <select
                                id="report-site"
                                value={form.site_id}
                                onChange={(event) =>
                                    update('site_id', event.target.value)
                                }
                            >
                                <option value="">All accessible sites</option>

                                {sites.map((site) => (
                                    <option key={site.id} value={site.id}>
                                        {site.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="report-filter-actions">
                            <button
                                type="submit"
                                className="management-primary"
                            >
                                Apply Filters
                            </button>

                            <button
                                type="button"
                                className="management-secondary"
                                onClick={clearFilters}
                            >
                                Reset
                            </button>
                        </div>
                    </form>
                </section>

                {/* PLATFORM OVERVIEW */}
                <div className="report-section-heading">
                    <div>
                        <h2>Platform Overview</h2>
                        <p>
                            Activity recorded within the selected period.
                        </p>
                    </div>
                </div>

                <div className="management-stats report-overview-grid">
                    <StatCard
                        icon="👥"
                        label="New Customers"
                        value={number(summary.customers)}
                    />

                    <StatCard
                        icon="📦"
                        label="Subscriptions"
                        value={number(summary.subscriptions)}
                    />

                    <StatCard
                        icon="🎟️"
                        label="Vouchers Redeemed"
                        value={number(summary.vouchers_redeemed)}
                    />

                    <StatCard
                        icon="📡"
                        label="WiFi Sessions"
                        value={number(summary.wifi_sessions)}
                    />
                </div>

                {/* FINANCIAL REPORTS */}
                <div className="report-section-heading">
                    <div>
                        <h2>Financial Reports</h2>
                        <p>
                            Each revenue stream and currency is reported separately.
                        </p>
                    </div>
                </div>

                <div className="report-financial-grid">
                    <CurrencyTable
                        title="WiFi Customer Revenue"
                        description="Successful customer package payments."
                        rows={wifiRevenue}
                        amountLabel="Collected"
                    />

                    <CurrencyTable
                        title="NACPASI SaaS Revenue"
                        description="Successful organization subscription payments."
                        rows={saasRevenue}
                        amountLabel="Collected"
                    />

                    <CurrencyTable
                        title="Redeemed Voucher Retail Value"
                        description="Retail value of vouchers redeemed by customers."
                        rows={voucherRetail}
                        amountLabel="Retail value"
                    />

                    <CurrencyTable
                        title="Voucher Agent Wholesale Sales"
                        description="Paid wholesale purchases by voucher agents."
                        rows={voucherWholesale}
                        amountLabel="Wholesale total"
                    />
                </div>

                {/* OPERATIONAL REPORTS */}
                <div className="report-section-heading">
                    <div>
                        <h2>Operational Reports</h2>
                        <p>
                            Customer, subscription, voucher and network activity.
                        </p>
                    </div>
                </div>

                <div className="report-operational-grid">
                    {/* CUSTOMERS */}
                    <section className="management-panel report-panel">
                        <div className="management-panel-heading">
                            <div>
                                <h3>Customer Statistics</h3>
                                <p>Customers created during this period.</p>
                            </div>
                        </div>

                        <div className="report-breakdown">
                            <div>
                                <span>Total customers</span>
                                <strong>{number(customerStats.total)}</strong>
                            </div>

                            <div>
                                <span>Active</span>
                                <strong>{number(customerStats.active)}</strong>
                            </div>

                            <div>
                                <span>Blocked</span>
                                <strong>{number(customerStats.blocked)}</strong>
                            </div>
                        </div>
                    </section>

                    {/* SUBSCRIPTIONS */}
                    <section className="management-panel report-panel">
                        <div className="management-panel-heading">
                            <div>
                                <h3>Subscription Statistics</h3>
                                <p>Subscriptions created during this period.</p>
                            </div>
                        </div>

                        <div className="report-breakdown">
                            <div>
                                <span>Total subscriptions</span>
                                <strong>{number(subscriptionStats.total)}</strong>
                            </div>

                            <div>
                                <span>Active</span>
                                <strong>{number(subscriptionStats.active)}</strong>
                            </div>

                            <div>
                                <span>Expired</span>
                                <strong>{number(subscriptionStats.expired)}</strong>
                            </div>
                        </div>
                    </section>

                    {/* VOUCHERS */}
                    <section className="management-panel report-panel">
                        <div className="management-panel-heading">
                            <div>
                                <h3>Voucher Statistics</h3>
                                <p>Voucher creation and redemption activity.</p>
                            </div>
                        </div>

                        <div className="report-breakdown">
                            <div>
                                <span>Created</span>
                                <strong>{number(voucherStats.created)}</strong>
                            </div>

                            <div>
                                <span>Available</span>
                                <strong>{number(voucherStats.available)}</strong>
                            </div>

                            <div>
                                <span>Assigned</span>
                                <strong>{number(voucherStats.assigned)}</strong>
                            </div>

                            <div>
                                <span>Redeemed</span>
                                <strong>{number(voucherStats.redeemed)}</strong>
                            </div>

                            <div>
                                <span>Voided</span>
                                <strong>{number(voucherStats.void)}</strong>
                            </div>
                        </div>
                    </section>

                    {/* WIFI SESSIONS */}
                    <section className="management-panel report-panel">
                        <div className="management-panel-heading">
                            <div>
                                <h3>WiFi Session & Data Usage</h3>
                                <p>Sessions started during this period.</p>
                            </div>
                        </div>

                        <div className="report-breakdown">
                            <div>
                                <span>Total sessions</span>
                                <strong>{number(sessionStats.total)}</strong>
                            </div>

                            <div>
                                <span>Active sessions</span>
                                <strong>{number(sessionStats.active)}</strong>
                            </div>

                            <div>
                                <span>Expired sessions</span>
                                <strong>{number(sessionStats.expired)}</strong>
                            </div>

                            <div>
                                <span>Data downloaded</span>
                                <strong>{bytes(sessionStats.bytes_in)}</strong>
                            </div>

                            <div>
                                <span>Data uploaded</span>
                                <strong>{bytes(sessionStats.bytes_out)}</strong>
                            </div>

                            <div>
                                <span>Total data usage</span>
                                <strong>{bytes(sessionStats.total_bytes)}</strong>
                            </div>
                        </div>
                    </section>
                </div>

                {/* FOOTNOTE */}
                <div className="report-footnote">
                    Reports are based on recorded transactions and activity.
                    WiFi payments and SaaS payments are intentionally kept
                    separate. Revenue totals are never combined across currencies.
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
