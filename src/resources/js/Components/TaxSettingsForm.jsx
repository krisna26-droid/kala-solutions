import React, { useEffect, useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import FormErrors from './FormErrors';
import { formatMoney, sourceLabel, useI18n } from '../i18n';

const KINDS = ['service_charge', 'tax'];

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';
const smallBtn = 'px-2.5 py-1 rounded-md border border-[#DCD9D0] text-[11px] font-medium text-zinc-700 hover:bg-zinc-50 disabled:opacity-50';

/** Name, kind, rate, order and compound fields shared by the add and edit forms. */
function RuleFields({ form, t, idPrefix }) {
    return (
        <>
            <div className="col-span-2">
                <label htmlFor={`${idPrefix}_name`} className={labelCls}>{t('tax.name')}</label>
                <input id={`${idPrefix}_name`} required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
            </div>
            <div>
                <label htmlFor={`${idPrefix}_kind`} className={labelCls}>{t('tax.kind')}</label>
                <select id={`${idPrefix}_kind`} value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value)} className={inputCls}>
                    {KINDS.map((kind) => (
                        <option key={kind} value={kind}>{t(`tax.kinds.${kind}`)}</option>
                    ))}
                </select>
            </div>
            <div>
                <label htmlFor={`${idPrefix}_rate`} className={labelCls}>{t('tax.rate')}</label>
                <input id={`${idPrefix}_rate`} type="number" required min={0.01} max={100} step={0.01} value={form.data.rate_percent} onChange={(e) => form.setData('rate_percent', e.target.value)} className={`${inputCls} font-mono`} />
            </div>
            <div>
                <label htmlFor={`${idPrefix}_order`} className={labelCls}>{t('tax.order')}</label>
                <input id={`${idPrefix}_order`} type="number" required min={1} max={20} value={form.data.calculation_order} onChange={(e) => form.setData('calculation_order', e.target.value)} className={`${inputCls} font-mono`} />
            </div>
            <label className="flex items-center gap-2 text-[11px] text-zinc-700 self-end pb-1.5">
                <input type="checkbox" checked={form.data.is_compound} onChange={(e) => form.setData('is_compound', e.target.checked)} />
                {t('tax.compound')}
            </label>
        </>
    );
}

const categoryLabel = (category, t) => (category === 'room' ? t('tax.scope_room') : t(`items.categories.${category}`));

/** Which charges the rule is added to, and the booking sources whose room nights it leaves out. */
function ScopeFields({ form, t, locale, categories, sources, idPrefix }) {
    const everything = form.data.applies_to.includes('everything');
    const toggleIn = (field, value) => {
        const list = form.data[field].filter((item) => item !== 'everything');
        form.setData(field, list.includes(value) ? list.filter((item) => item !== value) : [...list, value]);
    };

    return (
        <div className="col-span-3 grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-md border border-[#ECEAE4] bg-white p-2.5">
            <fieldset className="space-y-1">
                <legend className={labelCls}>{t('tax.scope')}</legend>
                <label className="flex items-center gap-2 text-[11px] text-zinc-700">
                    <input type="checkbox" checked={everything}
                        onChange={(e) => form.setData('applies_to', e.target.checked ? ['everything'] : [...categories])} />
                    {t('tax.scope_everything')}
                </label>
                {!everything && categories.map((category) => (
                    <label key={category} htmlFor={`${idPrefix}_cat_${category}`} className="flex items-center gap-2 pl-4 text-[11px] text-zinc-700">
                        <input id={`${idPrefix}_cat_${category}`} type="checkbox" checked={form.data.applies_to.includes(category)} onChange={() => toggleIn('applies_to', category)} />
                        {categoryLabel(category, t)}
                    </label>
                ))}
                <p className="text-[10px] text-zinc-500">{t('tax.scope_hint')}</p>
            </fieldset>
            <fieldset className="space-y-1">
                <legend className={labelCls}>{t('tax.excluded_sources')}</legend>
                <div className="grid grid-cols-2 gap-x-2 gap-y-1">
                    {sources.map((source) => (
                        <label key={source} htmlFor={`${idPrefix}_src_${source}`} className="flex items-center gap-2 text-[11px] text-zinc-700">
                            <input id={`${idPrefix}_src_${source}`} type="checkbox" checked={form.data.excluded_sources.includes(source)} onChange={() => toggleIn('excluded_sources', source)} />
                            {sourceLabel(source, locale)}
                        </label>
                    ))}
                </div>
                <p className="text-[10px] text-zinc-500">{t('tax.excluded_hint')}</p>
            </fieldset>
        </div>
    );
}

function EditRule({ rule, t, locale, categories, sources, onDone }) {
    const form = useForm({
        name: rule.name,
        kind: rule.kind,
        rate_percent: rule.rate_percent,
        calculation_order: rule.calculation_order,
        is_compound: rule.is_compound,
        applies_to: rule.applies_to ?? ['everything'],
        excluded_sources: rule.excluded_sources ?? [],
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/settings/tax-rules/${rule.id}`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="rounded-md border border-[#E7E5E0] bg-zinc-50 p-3 space-y-2.5">
            <FormErrors errors={form.errors} />
            <div className="grid grid-cols-3 gap-2.5">
                <RuleFields form={form} t={t} idPrefix={`edit_${rule.id}`} />
                <ScopeFields form={form} t={t} locale={locale} categories={categories} sources={sources} idPrefix={`edit_${rule.id}`} />
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onDone} className={smallBtn}>{t('tax.cancel')}</button>
                <button type="submit" disabled={form.processing} className="px-3 py-1 rounded-md bg-zinc-900 text-white text-[11px] font-medium hover:bg-zinc-800 disabled:opacity-50">
                    {t('tax.save_rule')}
                </button>
            </div>
        </form>
    );
}

/** Taxes and service charges of the active property, with a worked example of what they add up to. */
export default function TaxSettingsForm({ settings }) {
    const { t, locale } = useI18n();
    const { errors = {} } = usePage().props;
    const categories = settings?.categories ?? ['room'];
    const sources = settings?.sources ?? [];
    const [editing, setEditing] = useState(null);
    const rules = settings?.rules ?? [];
    const example = settings?.example;
    const inclusive = Boolean(settings?.prices_include_tax);

    const modeForm = useForm({ prices_include_tax: inclusive });
    // Next free position in the calculation order, kept current when rules are added (e.g. by the preset).
    const nextOrder = rules.reduce((max, rule) => Math.max(max, Number(rule.calculation_order) || 0), 0) + 1;
    const addForm = useForm({
        code: '', name: '', kind: 'tax', rate_percent: '', calculation_order: nextOrder, is_compound: false,
        applies_to: ['everything'], excluded_sources: [],
    });
    useEffect(() => {
        if (!addForm.data.code && !addForm.data.name) {
            addForm.setData('calculation_order', nextOrder);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [nextOrder]);

    const saveMode = (e) => {
        e.preventDefault();
        modeForm.post('/settings/tax-mode', { preserveScroll: true });
    };
    const addRule = (e) => {
        e.preventDefault();
        addForm.post('/settings/tax-rules', { preserveScroll: true, onSuccess: () => addForm.reset() });
    };
    const toggle = (rule) => router.post(`/settings/tax-rules/${rule.id}/toggle`, {}, { preserveScroll: true });
    const applyPreset = () => router.post('/settings/tax-rules/bali-preset', {}, { preserveScroll: true });

    return (
        <div className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-5 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('tax.title')}</h2>
                <p className="text-[11px] text-zinc-500 mt-1">{t('tax.applies_to_new')}</p>
            </div>

            <form onSubmit={saveMode} className="space-y-2">
                <span className={labelCls}>{t('tax.mode')}</span>
                {[false, true].map((value) => (
                    <label key={String(value)} className="flex items-start gap-2 text-[11px] text-zinc-700">
                        <input type="radio" name="prices_include_tax" className="mt-0.5" checked={modeForm.data.prices_include_tax === value} onChange={() => modeForm.setData('prices_include_tax', value)} />
                        <span>{value ? t('tax.mode_nett') : t('tax.mode_plus')}</span>
                    </label>
                ))}
                {modeForm.data.prices_include_tax !== inclusive && (
                    <button type="submit" disabled={modeForm.processing} className="px-3 py-1 rounded-md bg-zinc-900 text-white text-[11px] font-medium hover:bg-zinc-800 disabled:opacity-50">
                        {t('tax.save_mode')}
                    </button>
                )}
            </form>

            <div className="space-y-2">
                {rules.length === 0 ? (
                    <div className="rounded-md border border-dashed border-[#DCD9D0] p-3 space-y-2">
                        <p className="text-[11px] text-zinc-600">{t('tax.none_yet')}</p>
                        {errors.preset && <p className="text-[11px] text-rose-700">{errors.preset}</p>}
                        <button type="button" onClick={applyPreset} className={smallBtn}>{t('tax.bali_preset')}</button>
                    </div>
                ) : (
                    <table className="w-full text-left">
                        <thead>
                            <tr className="text-[10px] uppercase tracking-wider text-zinc-500 border-b border-[#ECEAE4]">
                                <th className="py-1.5 font-medium">{t('tax.order_short')}</th>
                                <th className="py-1.5 font-medium">{t('tax.name')}</th>
                                <th className="py-1.5 font-medium text-right">{t('tax.rate')}</th>
                                <th className="py-1.5 font-medium" />
                            </tr>
                        </thead>
                        <tbody>
                            {rules.map((rule) => (
                                <React.Fragment key={rule.id}>
                                    <tr className={`border-b border-[#F1EFEA] ${rule.is_active ? '' : 'text-zinc-400'}`}>
                                        <td className="py-2 font-mono">{rule.calculation_order}</td>
                                        <td className="py-2">
                                            <div className="font-medium">{rule.name} <span className="font-mono text-[10px] text-zinc-400">{rule.code}</span></div>
                                            <div className="text-[10px] text-zinc-500">
                                                {/* Skip the type when the name already says it, e.g. "Service Charge". */}
                                                {[
                                                    rule.name.trim().toLowerCase() === t(`tax.kinds.${rule.kind}`).toLowerCase() ? null : t(`tax.kinds.${rule.kind}`),
                                                    rule.is_compound ? t('tax.compound_short') : null,
                                                    rule.applies_to ? t('tax.scope_summary_some').replace(':list', rule.applies_to.map((c) => categoryLabel(c, t)).join(', ')) : null,
                                                    rule.excluded_sources ? t('tax.scope_summary_except').replace(':list', rule.excluded_sources.map((src) => sourceLabel(src, locale)).join(', ')) : null,
                                                    rule.is_active ? null : t('tax.inactive'),
                                                ].filter(Boolean).join(' · ')}
                                            </div>
                                        </td>
                                        <td className="py-2 text-right font-mono">{rule.rate_percent}%</td>
                                        <td className="py-2 text-right whitespace-nowrap space-x-1.5">
                                            <button type="button" onClick={() => setEditing(editing === rule.id ? null : rule.id)} className={smallBtn}>{t('tax.edit')}</button>
                                            <button type="button" onClick={() => toggle(rule)} className={smallBtn}>{rule.is_active ? t('tax.deactivate') : t('tax.activate')}</button>
                                        </td>
                                    </tr>
                                    {editing === rule.id && (
                                        <tr>
                                            <td colSpan={4} className="py-2">
                                                <EditRule rule={rule} t={t} locale={locale} categories={categories} sources={sources} onDone={() => setEditing(null)} />
                                            </td>
                                        </tr>
                                    )}
                                </React.Fragment>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            {example && example.lines.length > 0 && (
                <div className="rounded-md bg-zinc-50 border border-[#ECEAE4] p-3 space-y-1">
                    <p className="text-[11px] font-medium text-zinc-700">
                        {(inclusive ? t('tax.example_nett') : t('tax.example_plus')).replace(':amount', formatMoney(example.base_minor))}
                    </p>
                    <div className="flex justify-between text-[11px] text-zinc-600">
                        <span>{t('tax.example_base')}</span>
                        <span className="font-mono">{formatMoney(example.net_minor)}</span>
                    </div>
                    {example.lines.map((line) => (
                        <div key={line.code} className="flex justify-between text-[11px] text-zinc-600">
                            <span>{line.name}</span>
                            <span className="font-mono">{formatMoney(line.amount_minor)}</span>
                        </div>
                    ))}
                    <div className="flex justify-between text-[11px] font-semibold text-zinc-900 border-t border-[#E7E5E0] pt-1">
                        <span>{t('tax.example_total')}</span>
                        <span className="font-mono">{formatMoney(example.total_minor)}</span>
                    </div>
                </div>
            )}

            <form onSubmit={addRule} className="space-y-2.5 border-t border-[#ECEAE4] pt-4">
                <p className="text-[11px] font-semibold text-zinc-700">{t('tax.add')}</p>
                <FormErrors errors={addForm.errors} />
                <div className="grid grid-cols-3 gap-2.5">
                    <div>
                        <label htmlFor="tax_code" className={labelCls}>{t('tax.code')}</label>
                        <input id="tax_code" required maxLength={24} value={addForm.data.code} onChange={(e) => addForm.setData('code', e.target.value)} className={`${inputCls} font-mono uppercase`} placeholder="PB1" />
                    </div>
                    <RuleFields form={addForm} t={t} idPrefix="add" />
                    <ScopeFields form={addForm} t={t} locale={locale} categories={categories} sources={sources} idPrefix="add" />
                </div>
                <p className="text-[11px] text-zinc-500">{t('tax.compound_hint')}</p>
                <button type="submit" disabled={addForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                    {t('tax.add_button')}
                </button>
            </form>
        </div>
    );
}
