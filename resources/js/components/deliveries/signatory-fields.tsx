import { Plus, X } from 'lucide-react';
import type { DeliveryFormOptions } from '@/components/deliveries/delivery-types';
import InputError from '@/components/input-error';
import SupplierSearchBox from '@/components/purchase-orders/supplier-search-box';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

// One typed person. Both fields are plain text; position may stay empty.
export type TypedPerson = { name: string; position: string };

export const emptyPerson = (): TypedPerson => ({ name: '', position: '' });

type Props = {
    // The inspector list; empty = the name is typed.
    pool: DeliveryFormOptions['inspector_pool'];
    inspectors: TypedPerson[];
    endUser: TypedPerson;
    onInspectorsChange: (rows: TypedPerson[]) => void;
    onEndUserChange: (person: TypedPerson) => void;
    // options.min_inspectors / options.max_inspectors from the server.
    min: number;
    max: number;
    // The form's error bag. Keys: inspectors, inspectors.N.name, inspectors.N.position, end_user, end_user.name, end_user.position.
    errors: Record<string, string | undefined>;
};

// Step 5.2b: the end-user is typed by hand. Step R.6: inspectors are chosen from the inspector list, when there is one.
// The server checks every rule again when the delivery is saved; this component only makes typing easy.
export default function SignatoryFields({ pool, inspectors, endUser, onInspectorsChange, onEndUserChange, min, max, errors }: Props) {
    const canAdd = inspectors.length < max;
    const canRemove = inspectors.length > min;

    // Change one field of one row: copy the list, replace that row, hand the new list back to the form.
    const change = (index: number, field: keyof TypedPerson, value: string) =>
        onInspectorsChange(inspectors.map((row, i) => (i === index ? { ...row, [field]: value } : row)));

    const tidy = (text: string) => text.toLowerCase().replace(/\s+/g, ' ').trim();
    const same = (a: string, b: string) => tidy(a) === tidy(b);

    // The choices of one row: the list without the names picked in other rows. A name saved earlier that
    // is no longer on the list stays as an extra choice (id 0), so editing never loses it.
    const choicesFor = (index: number) => {
        const current = inspectors[index].name;
        const taken = inspectors.filter((_, i) => i !== index).map((r) => r.name);
        const choices = pool
            .filter((p) => !taken.some((name) => same(name, p.name)))
            .map((p) => ({ id: p.id, name: p.name, is_active: true, detail: [p.area, p.groups].filter(Boolean).join(' · ') }));

        if (current !== '' && !pool.some((p) => same(p.name, current))) {
            choices.unshift({ id: 0, name: current, is_active: true, detail: 'Saved earlier, not on the current list' });
        }

        return choices;
    };

    const choose = (index: number, id: string) => {
        const chosen = pool.find((p) => String(p.id) === id);

        if (chosen) {
            onInspectorsChange(inspectors.map((row, i) => (i === index ? { name: chosen.name, position: chosen.position ?? '' } : row)));
        }
    };

    return (
        <div className="space-y-6">
            <fieldset className="space-y-3">
                <legend className="text-sm leading-none font-medium">Inspectors</legend>

                {inspectors.map((row, index) => (
                    // The index is a fine key here: rows have no identity of their own, only their position in the list.
                    <div key={index} className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
                        <div className="space-y-1.5">
                            <Label htmlFor={`inspector-name-${index}`} className="text-xs text-muted-foreground">
                                Name
                            </Label>
                            {pool.length > 0 ? (
                                <SupplierSearchBox
                                    id={`inspector-name-${index}`}
                                    options={choicesFor(index)}
                                    value={String(choicesFor(index).find((c) => same(c.name, row.name))?.id ?? '')}
                                    onChange={(id) => choose(index, id)}
                                    required={false}
                                    placeholder="Type to search inspectors"
                                    emptyMessage="No inspector matches."
                                />
                            ) : (
                                <Input
                                    id={`inspector-name-${index}`}
                                    value={row.name}
                                    maxLength={150}
                                    autoComplete="off"
                                    onChange={(e) => change(index, 'name', e.target.value)}
                                />
                            )}
                            <InputError message={errors[`inspectors.${index}.name`]} />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor={`inspector-position-${index}`} className="text-xs text-muted-foreground">
                                Position (optional)
                            </Label>
                            <Input
                                id={`inspector-position-${index}`}
                                value={row.position}
                                maxLength={150}
                                autoComplete="off"
                                onChange={(e) => change(index, 'position', e.target.value)}
                            />
                            <InputError message={errors[`inspectors.${index}.position`]} />
                        </div>

                        {canRemove && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="sm:mt-6"
                                aria-label={`Remove inspector ${index + 1}`}
                                onClick={() => onInspectorsChange(inspectors.filter((_, i) => i !== index))}
                            >
                                <X className="size-4" />
                            </Button>
                        )}
                    </div>
                ))}

                <InputError message={errors.inspectors} />

                <Button type="button" variant="outline" size="sm" disabled={!canAdd} onClick={() => onInspectorsChange([...inspectors, emptyPerson()])}>
                    <Plus className="size-4" /> Add inspector
                </Button>
                {!canAdd && <p className="text-xs text-muted-foreground">At most {max} inspectors.</p>}
            </fieldset>

            <fieldset className="space-y-3">
                <legend className="text-sm leading-none font-medium">End-user</legend>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="space-y-1.5">
                        <Label htmlFor="end-user-name" className="text-xs text-muted-foreground">
                            Name
                        </Label>
                        <Input
                            id="end-user-name"
                            value={endUser.name}
                            maxLength={150}
                            autoComplete="off"
                            onChange={(e) => onEndUserChange({ ...endUser, name: e.target.value })}
                        />
                        <InputError message={errors['end_user.name']} />
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="end-user-position" className="text-xs text-muted-foreground">
                            Position (optional)
                        </Label>
                        <Input
                            id="end-user-position"
                            value={endUser.position}
                            maxLength={150}
                            autoComplete="off"
                            onChange={(e) => onEndUserChange({ ...endUser, position: e.target.value })}
                        />
                        <InputError message={errors['end_user.position']} />
                    </div>
                </div>

                <InputError message={errors.end_user} />
            </fieldset>
        </div>
    );
}