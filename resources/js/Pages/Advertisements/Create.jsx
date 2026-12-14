import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './Advertisements.css';
import './Create.css';

function Field({ label, required = false, error, children }) {
    return (
        <label className="ad-create-field">
            <span>
                {label}
                {required && <b> *</b>}
            </span>
            {children}
            {error && <small className="ad-create-error">{error}</small>}
        </label>
    );
}

export default function Create({
    organizations = [],
    sites = [],
    siteOnly = false,
}) {
    const {
        data,
        setData,
        post,
        processing,
        errors,
    } = useForm({
        organization_id: '',
        site_id: '',
        advertiser_name: '',
        business_name: '',
        contact_name: '',
        contact_email: '',
        contact_phone: '',
        title: '',
        message: '',
        // image: null,
        images: [],
        logo: null,
        image_alt: '',
        cta_text: '',
        destination_url: '',
        starts_at: '',
        ends_at: '',
    });

    // const [imagePreview, setImagePreview] = useState(null);

    const [imagePreviews, setImagePreviews] = useState([]);
    const [logoPreview, setLogoPreview] = useState(null);

    const availableSites = useMemo(
        () => sites.filter(
            site => String(site.organization_id) === String(data.organization_id)
        ),
        [sites, data.organization_id]
    );

    // useEffect(() => {
    //     return () => {
    //         if (imagePreview) URL.revokeObjectURL(imagePreview);
    //         if (logoPreview) URL.revokeObjectURL(logoPreview);
    //     };
    // }, [imagePreview, logoPreview]);

    useEffect(() => {
    return () => {
        imagePreviews.forEach((preview) => {
            URL.revokeObjectURL(preview.url);
        });

        if (logoPreview) {
            URL.revokeObjectURL(logoPreview);
        }
    };
}, [imagePreviews, logoPreview]);

    // const handleFile = (field, file) => {
    //     if (field === 'image') {
    //         setImagePreview(file ? URL.createObjectURL(file) : null);
    //     }

    //     if (field === 'logo') {
    //         setLogoPreview(file ? URL.createObjectURL(file) : null);
    //     }

    //     setData(field, file || null);
    // };

    const handleImages = (files) => {
    const selectedFiles = Array.from(files || []).slice(0, 5);

    const previews = selectedFiles.map((file) => ({
        name: file.name,
        url: URL.createObjectURL(file),
    }));

    setImagePreviews(previews);
    setData('images', selectedFiles);
};

    const submit = (event) => {
        event.preventDefault();

        post('/advertisements', {
            forceFormData: true,
            preserveScroll: true,
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Tengeneza Tangazo" />

            <main className="ad-page">
                <header className="ad-page-header">
                    <div>
                        <span className="ad-eyebrow">NACPASI CONNECT</span>
                        <h1>Tengeneza Tangazo</h1>
                        <p>
                            Jaza taarifa za tangazo na uchague eneo
                            litakalolionyesha kwenye captive portal.
                        </p>
                    </div>

                    <Link
                        href="/advertisements"
                        className="ad-button ad-button-light"
                    >
                        ← Rudi kwenye matangazo
                    </Link>
                </header>

                <section className="ad-create-panel">
                    <div className="ad-create-intro">
                        <h2>Taarifa za tangazo jipya</h2>
                        <p>
                            Tangazo litapokelewa kwa ajili ya ukaguzi.
                            Halitaonekana kwa wateja mpaka liidhinishwe
                            na kuchapishwa.
                        </p>
                    </div>

                    <form onSubmit={submit}>
                        <section className="ad-create-section">
                            <div className="ad-create-section-title">
                                <span>01</span>
                                <div>
                                    <h3>Eneo la tangazo</h3>
                                    <p>Chagua organization na site husika.</p>
                                </div>
                            </div>

                            <div className="ad-create-grid">
                                {!siteOnly && (
                                    <Field
                                        label="Organization"
                                        required
                                        error={errors.organization_id}
                                    >
                                        <select
                                            value={data.organization_id}
                                            required
                                            onChange={event => {
                                                setData('organization_id', event.target.value);
                                                setData('site_id', '');
                                            }}
                                        >
                                            <option value="">Chagua organization</option>
                                            {organizations.map(organization => (
                                                <option
                                                    key={organization.id}
                                                    value={organization.id}
                                                >
                                                    {organization.name}
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                )}

                                <Field
                                    label={siteOnly ? "Site yako" : "Site"}
                                    required={siteOnly}
                                    error={errors.site_id}
                                >
                                    <select
                                        value={data.site_id}
                                        required={siteOnly}
                                        disabled={!siteOnly && !data.organization_id}
                                        onChange={event => setData(
                                            'site_id',
                                            event.target.value
                                        )}
                                    >
                                        <option value="">
                                            {siteOnly
                                                ? "Chagua site unayosimamia"
                                                : "Organization nzima"}
                                        </option>
                                        {(siteOnly ? sites : availableSites).map(site => (
                                            <option key={site.id} value={site.id}>
                                                {site.name}
                                            </option>
                                        ))}
                                    </select>
                                    <small>
                                        {siteOnly
                                            ? "Tangazo litaunganishwa na site yako tu."
                                            : "Ukiacha wazi, tangazo litalengwa kwa organization nzima."}
                                    </small>
                                </Field>
                            </div>
                        </section>

                        <section className="ad-create-section">
                            <div className="ad-create-section-title">
                                <span>02</span>
                                <div>
                                    <h3>Taarifa za biashara</h3>
                                    <p>Maelezo ya mtangazaji na mawasiliano.</p>
                                </div>
                            </div>

                            <div className="ad-create-grid">
                                <Field
                                    label="Jina la mwombaji"
                                    required
                                    error={errors.advertiser_name}
                                >
                                    <input
                                        value={data.advertiser_name}
                                        onChange={event => setData(
                                            'advertiser_name',
                                            event.target.value
                                        )}
                                        maxLength="150"
                                        required
                                        placeholder="Jina kamili"
                                    />
                                </Field>

                                <Field
                                    label="Jina la biashara"
                                    error={errors.business_name}
                                >
                                    <input
                                        value={data.business_name}
                                        onChange={event => setData(
                                            'business_name',
                                            event.target.value
                                        )}
                                        maxLength="150"
                                        placeholder="Mfano: ABC Traders"
                                    />
                                </Field>

                                <Field
                                    label="Mtu wa mawasiliano"
                                    error={errors.contact_name}
                                >
                                    <input
                                        value={data.contact_name}
                                        onChange={event => setData(
                                            'contact_name',
                                            event.target.value
                                        )}
                                        maxLength="150"
                                        placeholder="Jina la mhusika"
                                    />
                                </Field>

                                <Field
                                    label="Namba ya simu"
                                    error={errors.contact_phone}
                                >
                                    <input
                                        type="tel"
                                        value={data.contact_phone}
                                        onChange={event => setData(
                                            'contact_phone',
                                            event.target.value
                                        )}
                                        maxLength="30"
                                        placeholder="+255..."
                                    />
                                </Field>

                                <Field
                                    label="Barua pepe"
                                    error={errors.contact_email}
                                >
                                    <input
                                        type="email"
                                        value={data.contact_email}
                                        onChange={event => setData(
                                            'contact_email',
                                            event.target.value
                                        )}
                                        maxLength="150"
                                        placeholder="biashara@example.com"
                                    />
                                </Field>
                            </div>
                        </section>

                        <section className="ad-create-section">
                            <div className="ad-create-section-title">
                                <span>03</span>
                                <div>
                                    <h3>Maudhui ya tangazo</h3>
                                    <p>Ujumbe utakaosomeka na wateja.</p>
                                </div>
                            </div>

                            <div className="ad-create-grid">
                                <Field
                                    label="Kichwa cha tangazo"
                                    required
                                    error={errors.title}
                                >
                                    <input
                                        value={data.title}
                                        onChange={event => setData(
                                            'title',
                                            event.target.value
                                        )}
                                        maxLength="150"
                                        required
                                        placeholder="Mfano: Punguzo la 20%"
                                    />
                                </Field>

                                <Field
                                    label="Maandishi ya kitufe"
                                    error={errors.cta_text}
                                >
                                    <input
                                        value={data.cta_text}
                                        onChange={event => setData(
                                            'cta_text',
                                            event.target.value
                                        )}
                                        maxLength="50"
                                        placeholder="Tembelea sasa"
                                    />
                                </Field>

                                <div className="ad-create-full">
                                    <Field
                                        label="Ujumbe wa tangazo"
                                        required
                                        error={errors.message}
                                    >
                                        <textarea
                                            value={data.message}
                                            onChange={event => setData(
                                                'message',
                                                event.target.value
                                            )}
                                            maxLength="500"
                                            rows="4"
                                            required
                                            placeholder="Eleza bidhaa au huduma unayotangaza..."
                                        />
                                        <small>{data.message.length}/500</small>
                                    </Field>
                                </div>

                                <div className="ad-create-full">
                                    <Field
                                        label="Link ya biashara (HTTPS)"
                                        error={errors.destination_url}
                                    >
                                        <input
                                            type="url"
                                            value={data.destination_url}
                                            onChange={event => setData(
                                                'destination_url',
                                                event.target.value
                                            )}
                                            maxLength="2048"
                                            placeholder="https://example.com"
                                        />
                                    </Field>
                                </div>
                            </div>
                        </section>

                        <section className="ad-create-section">
                            <div className="ad-create-section-title">
                                <span>04</span>
                                <div>
                                    <h3>Picha za tangazo</h3>
                                    <p>Picha kuu na logo ya biashara ni hiari.</p>
                                </div>
                            </div>

                            <div className="ad-create-grid">
                                <Field
                                    label="Picha kuu"
                                    error={errors.image}
                                >
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={event => handleFile(
                                            'image',
                                            event.target.files?.[0]
                                        )}
                                    />

                                    {imagePreview && (
                                        <img
                                            className="ad-create-image-preview"
                                            src={imagePreview}
                                            alt="Preview ya tangazo"
                                        />
                                    )}
                                </Field>

                                {/* <Field
                                    label="Logo ya biashara"
                                    error={errors.logo}
                                >
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={event => handleFile(
                                            'logo',
                                            event.target.files?.[0]
                                        )}
                                    />

                                    {logoPreview && (
                                        <img
                                            className="ad-create-logo-preview"
                                            src={logoPreview}
                                            alt="Preview ya logo"
                                        />
                                    )}
                                </Field> */}

                                <Field
                                    label="Picha za bidhaa / tangazo (Hadi 5)"
                                    error={errors.images || errors['images.0']}
                                >
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        multiple
                                        onChange={(event) => handleImages(event.target.files)}
                                    />

                                    <small>
                                        Unaweza kuchagua picha mbili au zaidi kwa pamoja.
                                        Kila picha isizidi 5MB.
                                    </small>

                                    {imagePreviews.length > 0 && (
                                        <div className="ad-create-images-preview">
                                            {imagePreviews.map((preview, index) => (
                                                <div
                                                    className="ad-create-image-item"
                                                    key={`${preview.name}-${index}`}
                                                >
                                                    <img
                                                        src={preview.url}
                                                        alt={`Picha ya tangazo ${index + 1}`}
                                                    />
                                                    <span>Picha {index + 1}</span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </Field>

                                <div className="ad-create-full">
                                    <Field
                                        label="Maelezo ya picha (alt text)"
                                        error={errors.image_alt}
                                    >
                                        <input
                                            value={data.image_alt}
                                            onChange={event => setData(
                                                'image_alt',
                                                event.target.value
                                            )}
                                            maxLength="180"
                                            placeholder="Eleza picha kwa ufupi"
                                        />
                                    </Field>
                                </div>
                            </div>
                        </section>

                        <section className="ad-create-section">
                            <div className="ad-create-section-title">
                                <span>05</span>
                                <div>
                                    <h3>Muda wa tangazo</h3>
                                    <p>
                                        Unaweza kupanga tarehe ya kuanza
                                        na kumalizika.
                                    </p>
                                </div>
                            </div>

                            <div className="ad-create-grid">
                                <Field
                                    label="Tarehe ya kuanza"
                                    error={errors.starts_at}
                                >
                                    <input
                                        type="datetime-local"
                                        value={data.starts_at}
                                        onChange={event => setData(
                                            'starts_at',
                                            event.target.value
                                        )}
                                    />
                                </Field>

                                <Field
                                    label="Tarehe ya kumalizika"
                                    error={errors.ends_at}
                                >
                                    <input
                                        type="datetime-local"
                                        value={data.ends_at}
                                        onChange={event => setData(
                                            'ends_at',
                                            event.target.value
                                        )}
                                    />
                                </Field>
                            </div>
                        </section>

                        <div className="ad-create-notice">
                            <strong>Hatua za uchapishaji</strong>
                            <p>
                                Tangazo litaanza katika hali ya
                                Imepokelewa na halitakuwa active.
                                Lazima likaguliwe, liidhinishwe na
                                kuchapishwa kabla ya kuonekana kwa wateja.
                            </p>
                        </div>

                        <div className="ad-create-footer">
                            <Link
                                href="/advertisements"
                                className="ad-button ad-button-light"
                            >
                                Ghairi
                            </Link>

                            <button
                                type="submit"
                                disabled={processing}
                                className="ad-button ad-button-primary"
                            >
                                {processing
                                    ? 'Inahifadhi...'
                                    : 'Wasilisha Tangazo'}
                            </button>
                        </div>
                    </form>
                </section>
            </main>
        </AuthenticatedLayout>
    );
}
