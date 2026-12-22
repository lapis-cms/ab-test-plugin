// The A/B Testing panel (More → A/B Testing): lists experiments, status badges,
// per-variant metrics (Impressions, Conversions, Rate %), statistical confidence,
// lifecycle controls (Create, Pause, Resume, Declare winner, Delete), and copyable <x-ab> snippets.
export default function (lapis) {
    const { api, h, t, toast } = lapis;
    const number = new Intl.NumberFormat(lapis.locale);
    const percent = new Intl.NumberFormat(lapis.locale, { minimumFractionDigits: 1, maximumFractionDigits: 2 });

    const slugify = (value) => String(value ?? '')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9:_-]+/g, '-')
        .replace(/-{2,}/g, '-')
        .replace(/^-|-$/g, '')
        .slice(0, 80);

    const snippetFor = (exp) => (exp.variants ?? ['a', 'b'])
        .map((variant) => `<x-ab experiment="${exp.slug}" variant="${variant}">\n    ...\n</x-ab>`)
        .join('\n');

    const copyText = async (text) => {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);
            return;
        }
        const area = h('textarea', { value: text, style: 'position:fixed;opacity:0;pointer-events:none' });
        document.body.append(area);
        area.select();
        document.execCommand('copy');
        area.remove();
    };

    const statusBadge = (exp) => {
        const cls = exp.status === 'running'
            ? 'lp-badge lp-badge-published'
            : exp.status === 'paused'
                ? 'lp-badge lp-badge-draft'
                : 'lp-badge';
        const label = t(`ab_test.status_${exp.status}`);
        return h('span', { class: cls }, exp.status === 'completed' && exp.winner ? `${label} · ${exp.winner}` : label);
    };

    const confidenceView = (exp) => {
        const sig = exp.significance ?? { zScore: 0, confidence: 0, significant: false, leader: null };
        const stats = exp.stats ?? [];
        const hasEnoughData = stats.length >= 2 && stats[0].impressions >= 30 && stats[1].impressions >= 30;

        if (sig.significant && sig.leader) {
            return h('div', {
                class: 'lp-callout',
                style: 'border-left:3px solid #2e8540;color:var(--lp-ink);font-size:13px;',
            }, t('ab_test.sig_reached', {
                confidence: percent.format(sig.confidence),
                leader: sig.leader,
                z: sig.zScore,
            }));
        }

        if (!hasEnoughData) {
            return h('div', { class: 'lp-callout', style: 'font-size:13px;' }, t('ab_test.sig_collecting'));
        }

        return h('div', { class: 'lp-callout', style: 'font-size:13px;' }, t('ab_test.sig_not_yet', {
            confidence: percent.format(sig.confidence),
            z: sig.zScore,
        }));
    };

    lapis.registerPanel('ab-test', {
        label: t('ab_test.title'),
        render(body) {
            let experiments = Array.isArray(lapis.plugin('ab-test')?.experiments)
                ? lapis.plugin('ab-test').experiments
                : [];
            let busy = false;

            const listHost = h('div', { style: 'display:grid;gap:14px;' });

            const nameInput = h('input', {
                class: 'lp-input',
                id: 'lp-ab-name',
                required: true,
                placeholder: t('ab_test.name_placeholder'),
            });
            const slugInput = h('input', {
                class: 'lp-input',
                id: 'lp-ab-slug',
                required: true,
                placeholder: t('ab_test.slug_placeholder'),
            });
            const variantsInput = h('input', {
                class: 'lp-input',
                id: 'lp-ab-variants',
                value: 'a, b',
                placeholder: 'a, b',
            });
            let slugTouched = false;
            nameInput.addEventListener('input', () => {
                if (!slugTouched) slugInput.value = slugify(nameInput.value);
            });
            slugInput.addEventListener('input', () => {
                slugTouched = slugInput.value.trim() !== '';
            });

            const runMutation = async (endpoint, payload, successKey) => {
                if (busy) return false;
                busy = true;
                try {
                    const data = await api(endpoint, payload);
                    if (Array.isArray(data.experiments)) experiments = data.experiments;
                    renderList();
                    if (successKey) toast(t(successKey));
                    return true;
                } catch (error) {
                    toast(error.message, 'error');
                    return false;
                } finally {
                    busy = false;
                }
            };

            const renderExperimentCard = (exp) => {
                const stats = exp.stats ?? [];
                const snippet = snippetFor(exp);

                const table = h('table', { class: 'lp-table' },
                    h('thead', {}, h('tr', {},
                        h('th', { scope: 'col' }, t('ab_test.variant')),
                        h('th', { scope: 'col', class: 'lp-num' }, t('ab_test.impressions')),
                        h('th', { scope: 'col', class: 'lp-num' }, t('ab_test.conversions')),
                        h('th', { scope: 'col', class: 'lp-num' }, t('ab_test.rate')),
                    )),
                    h('tbody', {}, ...stats.map((row) => {
                        const isWinner = exp.winner === row.variant;
                        return h('tr', {},
                            h('td', {},
                                h('code', {}, row.variant),
                                isWinner ? h('span', { style: 'margin-left:6px;font-size:12px;font-weight:600;' }, `★ ${t('ab_test.winner')}`) : null,
                            ),
                            h('td', { class: 'lp-num' }, number.format(row.impressions)),
                            h('td', { class: 'lp-num' }, number.format(row.conversions)),
                            h('td', { class: 'lp-num' }, `${percent.format(row.rate)}%`),
                        );
                    })),
                );

                const actions = h('div', { style: 'display:flex;flex-wrap:wrap;gap:6px;align-items:center;' });

                if (exp.status === 'running') {
                    actions.append(h('button', {
                        class: 'lp-btn lp-btn-secondary lp-btn-sm',
                        type: 'button',
                        onclick: () => runMutation('ab-test/status', { slug: exp.slug, status: 'paused' }, 'ab_test.paused'),
                    }, t('ab_test.pause')));
                } else {
                    actions.append(h('button', {
                        class: 'lp-btn lp-btn-secondary lp-btn-sm',
                        type: 'button',
                        onclick: () => runMutation('ab-test/status', { slug: exp.slug, status: 'running' }, 'ab_test.resumed'),
                    }, t('ab_test.resume')));
                }

                if (exp.status !== 'completed') {
                    const winnerSelect = h('select', {
                        class: 'lp-select',
                        style: 'height:28px;padding:0 8px;font-size:13px;width:auto;',
                        'aria-label': t('ab_test.declare_winner'),
                    }, ...(exp.variants ?? ['a', 'b']).map((v) => h('option', {
                        value: v,
                        selected: exp.significance?.leader === v,
                    }, v)));

                    actions.append(
                        winnerSelect,
                        h('button', {
                            class: 'lp-btn lp-btn-primary lp-btn-sm',
                            type: 'button',
                            onclick: () => runMutation('ab-test/status', {
                                slug: exp.slug,
                                status: 'completed',
                                winner: winnerSelect.value,
                            }, 'ab_test.winner_declared'),
                        }, t('ab_test.declare_winner')),
                    );
                }

                actions.append(h('button', {
                    class: 'lp-btn lp-btn-danger lp-btn-sm',
                    type: 'button',
                    onclick: async () => {
                        if (!confirm(t('ab_test.confirm_delete', { name: exp.name }))) return;
                        await runMutation('ab-test/delete', { slug: exp.slug }, 'ab_test.deleted');
                    },
                }, t('ab_test.delete')));

                const snippetBox = h('details', { style: 'font-size:12.5px;' },
                    h('summary', { style: 'cursor:pointer;color:var(--lp-muted);' }, t('ab_test.snippet')),
                    h('pre', {
                        style: 'margin:6px 0;padding:8px 10px;border-radius:8px;background:var(--lp-sheet-2);overflow:auto;font-size:12px;',
                    }, h('code', {}, snippet)),
                    h('button', {
                        class: 'lp-btn lp-btn-secondary lp-btn-sm',
                        type: 'button',
                        onclick: async () => {
                            try {
                                await copyText(snippet);
                                toast(t('ab_test.snippet_copied'));
                            } catch {
                                toast(t('ab_test.copy_failed'), 'error');
                            }
                        },
                    }, t('ab_test.copy_snippet')),
                );

                return h('article', {
                    style: 'display:grid;gap:10px;padding:12px 14px;border:1px solid var(--lp-line);border-radius:10px;',
                },
                    h('div', { style: 'display:flex;justify-content:space-between;align-items:baseline;gap:8px;flex-wrap:wrap;' },
                        h('div', { style: 'display:grid;gap:2px;' },
                            h('strong', {}, exp.name),
                            h('code', { style: 'font-size:12px;color:var(--lp-muted);' }, exp.slug),
                        ),
                        statusBadge(exp),
                    ),
                    table,
                    confidenceView(exp),
                    actions,
                    snippetBox,
                );
            };

            const renderList = () => {
                if (!experiments.length) {
                    listHost.replaceChildren(h('p', { class: 'lp-empty' }, t('ab_test.none')));
                    return;
                }
                listHost.replaceChildren(...experiments.map(renderExperimentCard));
            };

            const form = h('form', {
                style: 'display:grid;gap:10px;padding:12px 14px;border-radius:10px;background:var(--lp-sheet-2);',
                onsubmit: async (event) => {
                    event.preventDefault();
                    const variants = variantsInput.value.split(',').map((s) => s.trim()).filter(Boolean);
                    const ok = await runMutation('ab-test/create', {
                        name: nameInput.value.trim(),
                        slug: slugInput.value.trim(),
                        variants,
                    }, 'ab_test.created');
                    if (ok) {
                        nameInput.value = '';
                        slugInput.value = '';
                        variantsInput.value = 'a, b';
                        slugTouched = false;
                    }
                },
            },
                h('h3', { class: 'lp-group-title' }, t('ab_test.new_experiment')),
                h('div', { class: 'lp-row' },
                    h('div', { class: 'lp-field' }, h('label', { class: 'lp-label', for: 'lp-ab-name' }, t('ab_test.name')), nameInput),
                    h('div', { class: 'lp-field' }, h('label', { class: 'lp-label', for: 'lp-ab-slug' }, t('ab_test.slug')), slugInput),
                ),
                h('div', { class: 'lp-field' },
                    h('label', { class: 'lp-label', for: 'lp-ab-variants' }, t('ab_test.variants')),
                    variantsInput,
                    h('p', { class: 'lp-help' }, t('ab_test.variants_help')),
                ),
                h('div', {}, h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('ab_test.create'))),
            );

            renderList();
            body.append(form, listHost, h('p', { class: 'lp-help' }, t('ab_test.how')));

            api('ab-test')
                .then((data) => {
                    if (Array.isArray(data.experiments)) {
                        experiments = data.experiments;
                        renderList();
                    }
                })
                .catch((error) => toast(error.message, 'error'));
        },
    });
}
