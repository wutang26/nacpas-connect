import { useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    Breadcrumb, Heading, Stats, Alert, Pager, Empty, Status,
    CopyButton, money, date
} from '../VoucherUI';
import '../Vouchers.css';

export default function Show({
    batch,
    vouchers,
    generatedCodes = [],
    statistics = {}
}) {
    const { flash = {} } = usePage().props;

    const [selectedIds, setSelectedIds] = useState([]);
    const [paperWidth, setPaperWidth] = useState('58');
    const [previewUrl, setPreviewUrl] = useState('');
    const [previewIds, setPreviewIds] = useState(null);
    const [previewOpen, setPreviewOpen] = useState(false);

    const previewFrameRef = useRef(null);

    const toggleVoucher = (id) => {
        setSelectedIds(current =>
            current.includes(id)
                ? current.filter(item => item !== id)
                : [...current, id]
        );
    };

    const buildPreviewUrl = (ids = null) => {
        const params = new URLSearchParams();

        params.set('width', paperWidth);
        params.set('embedded', '1');

        if (ids?.length) {
            ids.forEach(id => params.append('ids[]', id));
        }

        return `/vouchers/batches/${batch.id}/print?${params.toString()}`;
    };

    const previewVouchers = (ids = null) => {
        setPreviewIds(ids);
        const url = buildPreviewUrl(ids);

        setPreviewUrl(url);
        setPreviewOpen(true);
    };

    const printPreview = () => {
        const frame = previewFrameRef.current;

        if (!frame?.contentWindow) {
            window.alert('Preview bado haijafunguka. Tafadhali subiri kidogo.');
            return;
        }

        frame.contentWindow.focus();
        frame.contentWindow.print();
    };

    const closePreview = () => {
        setPreviewOpen(false);
        setPreviewUrl('');
    };

    const closeBatch = () => {
        if (window.confirm('Una uhakika unataka kufunga batch hii?')) {
            router.patch(`/vouchers/batches/${batch.id}/close`);
        }
    };

    return (
        <AuthenticatedLayout>
            <Head title={`Batch ${batch.batch_number}`} />

            <main className="v-page">
                <Breadcrumb items={[
                    { label: 'Voucher Batches', href: '/vouchers/batches' },
                    { label: batch.batch_number }
                ]} />

                <Heading
                    title={batch.batch_number}
                    description={`${batch.site?.name || ''} • ${batch.package?.name || ''}`}
                    action={
                        <div className="v-actions">
                            <Link
                                href="/vouchers/batches"
                                className="v-button v-button-light"
                            >
                                ← Back
                            </Link>

                            {batch.status === 'active' && (
                                <button
                                    onClick={closeBatch}
                                    className="v-button v-button-danger"
                                >
                                    Close Batch
                                </button>
                            )}
                        </div>
                    }
                />

                <Alert flash={flash} />

                <Stats items={[
                    { label: 'Available', value: statistics.available },
                    { label: 'Assigned', value: statistics.assigned },
                    { label: 'Redeemed', value: statistics.redeemed },
                    { label: 'Voided', value: statistics.void },
                ]} />

                {/* Batch information */}
                <section className="v-panel">
                    <div className="v-panel-head">
                        <div>
                            <h2>Batch Information</h2>
                            <p>Pricing and batch configuration</p>
                        </div>

                        <Status value={batch.status} />
                    </div>

                    <div className="v-panel-body v-card-grid">
                        <div>
                            <span className="v-muted">Quantity generated</span>
                            <h3>{batch.generated_count ?? batch.quantity}</h3>
                        </div>

                        <div>
                            <span className="v-muted">Wholesale price</span>
                            <h3>{money(batch.wholesale_unit_price, batch.currency)}</h3>
                        </div>

                        <div>
                            <span className="v-muted">Retail price</span>
                            <h3>{money(batch.retail_unit_price, batch.currency)}</h3>
                        </div>

                        <div>
                            <span className="v-muted">Created</span>
                            <h3>{date(batch.created_at)}</h3>
                        </div>

                        <div>
                            <span className="v-muted">Expires</span>
                            <h3>{date(batch.expires_at)}</h3>
                        </div>

                        <div>
                            <span className="v-muted">Created by</span>
                            <h3>{batch.creator?.name || '—'}</h3>
                        </div>
                    </div>
                </section>

                {/* Newly generated codes */}
                {generatedCodes.length > 0 && (
                    <section className="v-panel">
                        <div className="v-panel-head">
                            <div>
                                <h2>Newly Generated Voucher Codes</h2>
                                <p>
                                    These codes are displayed once. Copy or save them securely now.
                                </p>
                            </div>

                            <CopyButton
                                value={generatedCodes.join('\n')}
                                label="Copy All Codes"
                            />
                        </div>

                        <div className="v-panel-body">
                            <div className="v-code-list">
                                {generatedCodes.map((code, i) => (
                                    <div className="v-code" key={`${code}-${i}`}>
                                        <span>{code}</span>
                                        <CopyButton value={code} />
                                    </div>
                                ))}
                            </div>

                            <div className="v-note">
                                Hifadhi codes hizi kwa usalama. Baada ya kuondoka kwenye ukurasa huu,
                                hazitaonyeshwa tena kwenye sehemu hii.
                            </div>
                        </div>
                    </section>
                )}

                {/* Voucher inventory */}
                <section className="v-panel">
                    <div className="v-panel-head">
                        <div>
                            <h2>Voucher Inventory</h2>
                            <p>
                                Codes zinaonyeshwa kwa suffix tu. Admin anaweza kuchapisha
                                inventory ambayo haijakabidhiwa kwa agent.
                            </p>
                        </div>

                        <span className="v-muted">
                            {vouchers?.total || 0} vouchers
                        </span>
                    </div>

                    <div className="v-panel-body">
                        <div
                            className="v-actions"
                            style={{
                                justifyContent: 'space-between',
                                flexWrap: 'wrap',
                                alignItems: 'center'
                            }}
                        >
                            <div className="v-actions" style={{ flexWrap: 'wrap' }}>
                                <label>
                                    Paper size{' '}
                                    <select
                                        value={paperWidth}
                                        onChange={e => setPaperWidth(e.target.value)}
                                        className="v-input"
                                    >
                                        <option value="58">58mm Thermal</option>
                                        <option value="80">80mm Thermal</option>
                                        <option value="a4">A4 - 12 vouchers per page</option>
                                    </select>
                                </label>

                                <button
                                    type="button"
                                    className="v-button v-button-primary"
                                    disabled={
                                        batch.status !== 'active' ||
                                        !statistics.available
                                    }
                                    onClick={() => previewVouchers()}
                                >
                                    Preview All Available ({statistics.available || 0})
                                </button>

                                <button
                                    type="button"
                                    className="v-button v-button-light"
                                    disabled={
                                        !selectedIds.length ||
                                        batch.status !== 'active'
                                    }
                                    onClick={() => previewVouchers(selectedIds)}
                                >
                                    Preview Selected ({selectedIds.length})
                                </button>
                            </div>

                            <span className="v-muted">
                                Only unassigned vouchers can be printed here.
                            </span>
                        </div>
                    </div>

                    {/* Embedded preview inside AuthenticatedLayout */}
                    {previewOpen && (
                        <div
                            className="v-panel-body"
                            style={{ borderTop: '1px solid #e2e8f0' }}
                        >
                            <div
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    justifyContent: 'space-between',
                                    flexWrap: 'wrap',
                                    gap: 12,
                                    marginBottom: 16
                                }}
                            >
                                <div>
                                    <h2 style={{ margin: 0 }}>Voucher Print Preview</h2>
                                    <p className="v-muted" style={{ margin: '5px 0 0' }}>
                                        Preview yako iko ndani ya NACPASI Dashboard.
                                        Hakikisha layout iko sawa kabla ya kuchapisha.
                                    </p>
                                </div>

                                <div
                                    className="v-actions"
                                    style={{ flexWrap: 'wrap' }}
                                >
                                    <button
                                        type="button"
                                        className="v-button v-button-primary"
                                        onClick={printPreview}
                                    >
                                        Print / Save as PDF
                                    </button>

                                    <button
                                        type="button"
                                        className="v-button v-button-light"
                                        onClick={() => previewVouchers(previewIds)}
                                    >
                                        Refresh Preview
                                    </button>

                                    <button
                                        type="button"
                                        className="v-button v-button-danger"
                                        onClick={closePreview}
                                    >
                                        Close Preview
                                    </button>
                                </div>
                            </div>

                            <div
                                style={{
                                    width: '100%',
                                    overflow: 'hidden',
                                    border: '1px solid #dbe3df',
                                    borderRadius: 10,
                                    background: '#e9ecef'
                                }}
                            >
                                <iframe
                                    key={previewUrl}
                                    ref={previewFrameRef}
                                    src={previewUrl}
                                    title="NACPASI Voucher Print Preview"
                                    style={{
                                        display: 'block',
                                        width: '100%',
                                        height: '1100px',
                                        border: 0,
                                        background: '#fff'
                                    }}
                                />
                            </div>

                            <div className="v-note" style={{ marginTop: 12 }}>
                                Kwa A4, chagua Paper size: A4. Katika print dialog,
                                chagua A4 na Portrait. Unaweza kuchagua Save as PDF.
                                Kwa thermal printer, chagua 58mm au 80mm kulingana na printer yako.
                            </div>
                        </div>
                    )}

                    <div className="v-table-wrap">
                        <table className="v-table">
                            <thead>
                                <tr>
                                    <th>Select</th>
                                    <th>Code Suffix</th>
                                    <th>Retail Price</th>
                                    <th>Agent</th>
                                    <th>Status</th>
                                    <th>Assigned</th>
                                    <th>Redeemed</th>
                                    <th>Expires</th>
                                </tr>
                            </thead>

                            <tbody>
                                {vouchers?.data?.length ? (
                                    vouchers.data.map(v => (
                                        <tr key={v.id}>
                                            <td>
                                                {v.status === 'available' && (
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedIds.includes(v.id)}
                                                        onChange={() => toggleVoucher(v.id)}
                                                        aria-label={`Select voucher ending ${v.code_suffix}`}
                                                    />
                                                )}
                                            </td>

                                            <td>
                                                <strong>•••• {v.code_suffix}</strong>
                                            </td>

                                            <td>
                                                {money(v.retail_price, v.currency)}
                                            </td>

                                            <td>
                                                {v.agent?.user?.name || '—'}
                                            </td>

                                            <td>
                                                <Status value={v.status} />
                                            </td>

                                            <td>{date(v.assigned_at)}</td>
                                            <td>{date(v.redeemed_at)}</td>
                                            <td>{date(v.expires_at)}</td>
                                        </tr>
                                    ))
                                ) : (
                                    <tr>
                                        <td colSpan="8">
                                            <Empty>No vouchers found.</Empty>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <Pager links={vouchers?.links || []} />
                </section>
            </main>
        </AuthenticatedLayout>
    );
}
