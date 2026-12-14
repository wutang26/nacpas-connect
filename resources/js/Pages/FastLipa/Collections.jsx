import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import '../Management/Management.css';

export default function Collections({
    payments,
    filters = {},
    statistics = {},
}) {
    const [search, setSearch] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');
    const [dateFrom, setDateFrom] = useState(filters.date_from || '');
    const [dateTo, setDateTo] = useState(filters.date_to || '');

    const paymentList = payments?.data || [];
    const paginationLinks = payments?.links || [];

    const money = (amount, currency = 'TZS') =>
        `${currency} ${Number(amount || 0).toLocaleString('en-US', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        })}`;

    const formatDate = (value) => {
        if (!value) return '—';

        const date = new Date(value);

        if (Number.isNaN(date.getTime())) return '—';

        return date.toLocaleString('en-GB', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    };

    const applyFilters = (nextStatus = status) => {
        router.get('/finance/fastlipa/collections', {
            q: search,
            status: nextStatus,
            date_from: dateFrom,
            date_to: dateTo,
        }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const clearFilters = () => {
        setSearch('');
        setStatus('');
        setDateFrom('');
        setDateTo('');

        router.get('/finance/fastlipa/collections', {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const selectStatus = (value) => {
        setStatus(value);
        applyFilters(value);
    };

    const statusLabel = (value) => {
        const labels = {
            successful: 'Completed',
            pending: 'Pending',
            failed: 'Failed',
            refunded: 'Refunded',
        };

        return labels[value] || 'Unknown';
    };

    const statusClass = (value) => {
        if (value === 'successful') return 'successful';
        if (value === 'pending') return 'pending';

        return 'failed';
    };

    const tabs = [
        { value: '', label: 'All', count: statistics.total },
        { value: 'successful', label: 'Completed', count: statistics.successful },
        { value: 'pending', label: 'Pending', count: statistics.pending },
        { value: 'cancelled', label: 'Failed / Cancelled', count: statistics.cancelled },
    ];

    return (
        <AuthenticatedLayout>
            <Head title="FastLipa Collections" />

            <div className="management-page fastlipa-collections-page">
                <div className="management-heading">
                    <div>
                        <h1>Transactions</h1>
                        <p>
                            Every payment collected through NACPASI using
                            FastLipa. Select a transaction to review its
                            available payment details.
                        </p>
                    </div>
                </div>

                <div className="management-alert" style={{
                    background: '#f0f7f3',
                    borderLeft: '4px solid #218653',
                    color: '#24543a',
                }}>
                    This page displays NACPASI payment records. It is not a
                    complete FastLipa merchant account statement.
                </div>

                <div className="management-stats fastlipa-summary">
                    <div className="management-stat">
                        <div className="management-stat-icon">💰</div>
                        <div>
                            <span>Total Collected</span>
                            <strong>{money(statistics.total_collected)}</strong>
                        </div>
                    </div>

                    <div className="management-stat fastlipa-stat-completed">
                        <div className="management-stat-icon">✓</div>
                        <div>
                            <span>Completed</span>
                            <strong>
                                {Number(statistics.successful || 0).toLocaleString('en-US')}
                            </strong>
                        </div>
                    </div>

                    <div className="management-stat fastlipa-stat-pending">
                        <div className="management-stat-icon">⏳</div>
                        <div>
                            <span>Pending</span>
                            <strong>
                                {Number(statistics.pending || 0).toLocaleString('en-US')}
                            </strong>
                        </div>
                    </div>

                    <div className="management-stat fastlipa-stat-failed">
                        <div className="management-stat-icon">⚠</div>
                        <div>
                            <span>Failed / Cancelled</span>
                            <strong>
                                {Number(statistics.cancelled || 0).toLocaleString('en-US')}
                            </strong>
                        </div>
                    </div>
                </div>

                <div className="management-panel">
                    <div className="fastlipa-transactions-heading">
                        <div>
                            <h3>All Transactions</h3>
                            <p>
                                Review and search customer payments received
                                through FastLipa.
                            </p>
                        </div>

                        <span className="management-count">
                            {payments?.total ?? 0} transactions
                        </span>
                    </div>

                    <div className="fastlipa-tabs" role="tablist" aria-label="Transaction status">
                        {tabs.map((tab) => (
                            <button
                                key={tab.value}
                                type="button"
                                role="tab"
                                aria-selected={status === tab.value}
                                className={`fastlipa-tab ${status === tab.value ? 'active' : ''}`}
                                onClick={() => selectStatus(tab.value)}
                            >
                                {tab.label}
                                <span>{Number(tab.count || 0).toLocaleString('en-US')}</span>
                            </button>
                        ))}
                    </div>

                    <form className="management-filters fastlipa-filters" onSubmit={(event) => {
                        event.preventDefault();
                        applyFilters();
                    }}>
                        <div className="management-field grow">
                            <label htmlFor="fastlipa-search">Search transactions</label>
                            <input
                                id="fastlipa-search"
                                type="search"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Transaction ID, reference, phone..."
                            />
                        </div>

                        <div className="management-field" style={{ flex: '0 1 165px' }}>
                            <label htmlFor="fastlipa-from">Date From</label>
                            <input
                                id="fastlipa-from"
                                type="date"
                                value={dateFrom}
                                onChange={(event) => setDateFrom(event.target.value)}
                            />
                        </div>

                        <div className="management-field" style={{ flex: '0 1 165px' }}>
                            <label htmlFor="fastlipa-to">Date To</label>
                            <input
                                id="fastlipa-to"
                                type="date"
                                value={dateTo}
                                onChange={(event) => setDateTo(event.target.value)}
                            />
                        </div>

                        <button className="management-primary" type="submit">
                            Search
                        </button>

                        <button
                            className="management-secondary"
                            type="button"
                            onClick={clearFilters}
                        >
                            Clear
                        </button>
                    </form>

                    {paymentList.length === 0 ? (
                        <div className="management-empty">
                            <div style={{ fontSize: 32, marginBottom: 10 }}>
                                💳
                            </div>
                            <strong>No Transactions Found</strong>
                            <p>
                                No FastLipa payments match the selected filters.
                            </p>
                        </div>
                    ) : (
                        <div className="management-table-wrap fastlipa-table-wrap">
                            <table className="management-table fastlipa-table">
                                <thead>
                                    <tr>
                                        <th>Transaction ID</th>
                                        <th>Payment Link</th>
                                        <th>Reference</th>
                                        <th>Amount (TZS)</th>
                                        <th>Fee</th>
                                        <th>Network</th>
                                        <th>Phone</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    {paymentList.map((payment) => (
                                        <tr key={payment.id}>
                                            <td>
                                                <strong className="fastlipa-transaction-id">
                                                    {payment.provider_reference || '—'}
                                                </strong>
                                            </td>

                                            <td>
                                                <span className="fastlipa-unavailable">—</span>
                                            </td>

                                            <td>
                                                <strong className="fastlipa-reference">
                                                    {payment.internal_reference || '—'}
                                                </strong>
                                            </td>

                                            <td className="fastlipa-amount">
                                                {money(payment.amount, payment.currency)}
                                            </td>

                                            <td>
                                                <span className="fastlipa-unavailable">—</span>
                                            </td>

                                            <td>
                                                <span className="fastlipa-unavailable">—</span>
                                            </td>

                                            <td className="fastlipa-phone">
                                                {payment.phone || payment.customer?.phone || '—'}
                                            </td>

                                            <td>
                                                <span className={`management-status ${statusClass(payment.status)}`}>
                                                    {statusLabel(payment.status)}
                                                </span>
                                            </td>

                                            <td className="fastlipa-date">
                                                {formatDate(payment.paid_at || payment.created_at)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {paginationLinks.length > 3 && (
                        <div className="management-pagination">
                            <span>
                                Showing {payments.from || 0}–{payments.to || 0}
                                {' '}of {payments.total || 0} transactions
                            </span>

                            <div className="management-pagination-links">
                                {paginationLinks.map((link, index) => {
                                    const label = link.label
                                        .replace('&laquo;', '«')
                                        .replace('&raquo;', '»')
                                        .replace(/<[^>]*>/g, '');

                                    if (!link.url) {
                                        return (
                                            <span key={index} className="disabled">
                                                {label}
                                            </span>
                                        );
                                    }

                                    return (
                                        <Link
                                            key={index}
                                            href={link.url}
                                            className={link.active ? 'current' : ''}
                                            preserveScroll
                                        >
                                            {label}
                                        </Link>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
            </div>

            <style>{`
                .fastlipa-collections-page .fastlipa-summary {
                    grid-template-columns: repeat(4, minmax(0, 1fr));
                }

                /* FastLipa transaction summary status colors */
                .fastlipa-summary .fastlipa-stat-completed {
                    background: #f1faf4;
                    border: 1px solid #d9efdf;
                }

                .fastlipa-summary .fastlipa-stat-completed .management-stat-icon {
                    background: #e1f4e7;
                    color: #16834a;
                }

                .fastlipa-summary .fastlipa-stat-completed span,
                .fastlipa-summary .fastlipa-stat-completed strong {
                    color: #16834a;
                }

                .fastlipa-summary .fastlipa-stat-pending {
                    background: #fff9ed;
                    border: 1px solid #f5e6c5;
                }

                .fastlipa-summary .fastlipa-stat-pending .management-stat-icon {
                    background: #fff0cf;
                    color: #b77908;
                }

                .fastlipa-summary .fastlipa-stat-pending span,
                .fastlipa-summary .fastlipa-stat-pending strong {
                    color: #b77908;
                }

                .fastlipa-summary .fastlipa-stat-failed {
                    background: #fff3f3;
                    border: 1px solid #f4dddd;
                }

                .fastlipa-summary .fastlipa-stat-failed .management-stat-icon {
                    background: #fde5e5;
                    color: #c43d43;
                }

                .fastlipa-summary .fastlipa-stat-failed span,
                .fastlipa-summary .fastlipa-stat-failed strong {
                    color: #c43d43;
                }

                .fastlipa-transactions-heading {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    gap: 16px;
                    padding: 4px 0 18px;
                }

                .fastlipa-transactions-heading h3 {
                    margin: 0 0 5px;
                }

                .fastlipa-transactions-heading p {
                    margin: 0;
                    color: #718078;
                    font-size: 12px;
                }

                .fastlipa-tabs {
                    display: flex;
                    align-items: center;
                    gap: 22px;
                    overflow-x: auto;
                    border-bottom: 1px solid #e8eee9;
                    margin-bottom: 18px;
                }

                .fastlipa-tab {
                    display: inline-flex;
                    align-items: center;
                    gap: 7px;
                    flex-shrink: 0;
                    padding: 12px 2px;
                    border: 0;
                    border-bottom: 2px solid transparent;
                    background: transparent;
                    color: #65736b;
                    font-size: 12px;
                    font-weight: 600;
                    cursor: pointer;
                }

                .fastlipa-tab span {
                    padding: 2px 7px;
                    border-radius: 20px;
                    background: #f0f3f1;
                    color: #637168;
                    font-size: 10px;
                }

                .fastlipa-tab.active {
                    border-bottom-color: #218653;
                    color: #176b42;
                }

                .fastlipa-tab.active span {
                    background: #e8f4ec;
                    color: #176b42;
                }

                .fastlipa-table-wrap {
                    width: 100%;
                    overflow-x: auto;
                    border: 1px solid #edf1ee;
                    border-radius: 8px;
                }

                .fastlipa-table {
                    min-width: 1120px;
                    width: 100%;
                    border-collapse: collapse;
                }

                .fastlipa-table th {
                    padding: 13px 12px;
                    background: #f7faf8;
                    color: #68776e;
                    font-size: 10px;
                    font-weight: 700;
                    white-space: nowrap;
                }

                .fastlipa-table td {
                    padding: 15px 12px;
                    color: #34443a;
                    font-size: 11px;
                    border-top: 1px solid #edf1ee;
                    vertical-align: middle;
                }

                .fastlipa-table tbody tr:hover {
                    background: #fbfdfb;
                }

                .fastlipa-transaction-id {
                    color: #176b42;
                    white-space: nowrap;
                }

                .fastlipa-reference {
                    color: #47574d;
                    white-space: nowrap;
                    font-size: 10px;
                }

                .fastlipa-amount {
                    font-weight: 700;
                    white-space: nowrap;
                }

                .fastlipa-phone,
                .fastlipa-date {
                    white-space: nowrap;
                }

                .fastlipa-unavailable {
                    color: #a0aaa3;
                }

                @media (max-width: 900px) {
                    .fastlipa-collections-page .fastlipa-summary {
                        grid-template-columns: repeat(2, minmax(0, 1fr));
                    }
                }

                @media (max-width: 560px) {
                    .fastlipa-collections-page .fastlipa-summary {
                        grid-template-columns: 1fr;
                    }

                    .fastlipa-transactions-heading {
                        align-items: flex-start;
                        flex-direction: column;
                    }

                    .fastlipa-tabs {
                        gap: 16px;
                    }
                }
            `}</style>
        </AuthenticatedLayout>
    );
}
