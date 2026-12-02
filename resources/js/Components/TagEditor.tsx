import { useEffect, useId, useRef, useState } from 'react';
import Icon from '@/Components/Icon';
import { json } from '@/lib/http';

export interface TagCard { id: number; name: string; color: number; count?: number }

/** Tag chip in its colour; with onRemove it gets a small × button. */
export function TagChip({ tag, onRemove }: { tag: TagCard; onRemove?: () => void }) {
    return (
        <span className={`tag t${tag.color}`}>
            {tag.name}
            {onRemove && (
                <button type="button" onClick={onRemove} aria-label={`Remove tag ${tag.name}`}>
                    <Icon name="x" size={12} />
                </button>
            )}
        </span>
    );
}

/**
 * Tag box: type to find an existing tag (with how many files use it) or create a new one.
 * Enter adds the highlighted suggestion, or the typed name when nothing matches.
 */
export function TagInput({ onPick, placeholder = 'Add a tag', exclude = [] }: {
    onPick: (name: string) => void; placeholder?: string; exclude?: string[];
}) {
    const [text, setText] = useState('');
    const [list, setList] = useState<TagCard[]>([]);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const id = useId();
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const ctl = new AbortController();
        const t = setTimeout(() => {
            fetch(`/tags?q=${encodeURIComponent(text.trim())}`, { headers: { Accept: 'application/json' }, signal: ctl.signal })
                .then((r) => r.json())
                .then((d: TagCard[]) => {
                    setList(d.filter((x) => !exclude.includes(x.name)).slice(0, 8));
                    setActive(0);
                })
                .catch(() => undefined);
        }, 120);
        return () => {
            clearTimeout(t);
            ctl.abort();
        };
    }, [text, open]); // eslint-disable-line react-hooks/exhaustive-deps

    const clean = text.trim().toLowerCase();
    const exact = list.some((x) => x.name === clean);
    const options: { name: string; tag?: TagCard }[] = [
        ...list.map((t) => ({ name: t.name, tag: t })),
        ...(clean && !exact && !exclude.includes(clean) ? [{ name: clean }] : []),
    ];

    function pick(name: string) {
        if (!name.trim()) return;
        onPick(name.trim());
        setText('');
        setOpen(false);
    }

    return (
        <div className="combo" ref={box} onBlur={(e) => !box.current?.contains(e.relatedTarget as Node) && setOpen(false)}>
            <input
                className="inp"
                value={text}
                placeholder={placeholder}
                maxLength={40}
                role="combobox"
                aria-expanded={open && options.length > 0}
                aria-controls={id}
                aria-autocomplete="list"
                aria-label={placeholder}
                onFocus={() => setOpen(true)}
                onChange={(e) => {
                    setText(e.target.value);
                    setOpen(true);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown') { setActive((a) => Math.min(a + 1, options.length - 1)); e.preventDefault(); }
                    else if (e.key === 'ArrowUp') { setActive((a) => Math.max(a - 1, 0)); e.preventDefault(); }
                    else if (e.key === 'Enter') { e.preventDefault(); pick(options[active]?.name ?? text); }
                    else if (e.key === 'Escape') setOpen(false);
                }}
            />
            {open && options.length > 0 && (
                <ul className="menu" id={id} role="listbox">
                    {options.map((o, i) => (
                        <li
                            key={o.name}
                            role="option"
                            aria-selected={i === active}
                            className={i === active ? 'on' : ''}
                            onMouseDown={(e) => { e.preventDefault(); pick(o.name); }}
                            onMouseEnter={() => setActive(i)}
                        >
                            {o.tag ? (
                                <>
                                    <TagChip tag={o.tag} />
                                    <span className="sup">used on {o.tag.count ?? 0} file{o.tag.count === 1 ? '' : 's'}</span>
                                </>
                            ) : (
                                <>
                                    <Icon name="plus" size={14} />
                                    Create tag “{o.name}”
                                </>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** The tags of one file, with add/remove for people who can edit. */
export function FileTags({ fileId, tags, canEdit, onChange }: {
    fileId: number; tags: TagCard[]; canEdit: boolean; onChange: () => void;
}) {
    const [error, setError] = useState<string | null>(null);
    const add = (name: string) => json('POST', '/tags/apply', { file_ids: [fileId], name }).then(onChange).catch((e) => setError((e as Error).message));
    const remove = (t: TagCard) => json('POST', `/tags/${t.id}/remove`, { file_ids: [fileId] }).then(onChange).catch((e) => setError((e as Error).message));

    return (
        <section>
            <div className="eyebrow" style={{ marginBottom: 8 }}>Tags</div>
            <div className="row" style={{ gap: 6, flexWrap: 'wrap', marginBottom: canEdit ? 8 : 0 }}>
                {tags.length === 0 && <span className="sup">{canEdit ? 'No tags yet.' : 'No tags.'}</span>}
                {tags.map((t) => <TagChip key={t.id} tag={t} onRemove={canEdit ? () => remove(t) : undefined} />)}
            </div>
            {canEdit && <TagInput onPick={add} exclude={tags.map((t) => t.name)} />}
            {error && <p className="err" style={{ margin: '6px 0 0' }}>{error}</p>}
            {!canEdit && <p className="sup" style={{ margin: '6px 0 0' }}>You can see and search tags here, but only people who can edit this folder change them.</p>}
        </section>
    );
}
