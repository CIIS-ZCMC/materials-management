import { Link, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type EditableInspector = {
    id: number;
    name: string;
    position: string | null;
    area: string | null;
    groups: string | null;
    is_active: boolean;
};

type Props = {
    mode: 'create' | 'edit';
    inspector?: EditableInspector;
};

export default function InspectorForm({ mode, inspector }: Props) {
    const form = useForm({
        name: inspector?.name ?? '',
        position: inspector?.position ?? '',
        area: inspector?.area ?? '',
        groups: inspector?.groups ?? '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();

        if (mode === 'create') {
            form.post('/inspectors');
        } else if (inspector) {
            form.put(`/inspectors/${inspector.id}`);
        }
    };

    return (
        <form onSubmit={submit} className="space-y-6">
            <Card>
                <CardHeader>
                    <CardTitle>Inspector details</CardTitle>
                    <CardDescription>
                        Only the name is required. Write it as it should appear
                        on the delivery.
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            value={form.data.name}
                            maxLength={150}
                            required
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="position">Position</Label>
                        <Input
                            id="position"
                            value={form.data.position}
                            maxLength={150}
                            onChange={(e) =>
                                form.setData('position', e.target.value)
                            }
                        />
                        <InputError message={form.errors.position} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="area">Area assigned</Label>
                        <Input
                            id="area"
                            value={form.data.area}
                            maxLength={255}
                            onChange={(e) =>
                                form.setData('area', e.target.value)
                            }
                        />
                        <InputError message={form.errors.area} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="groups">Supply groups</Label>
                        <Input
                            id="groups"
                            value={form.data.groups}
                            maxLength={500}
                            placeholder="Separate with a semicolon ( ; )"
                            onChange={(e) =>
                                form.setData('groups', e.target.value)
                            }
                        />
                        <InputError message={form.errors.groups} />
                    </div>
                </CardContent>
            </Card>

            <div className="flex items-center gap-3">
                <Button type="submit" disabled={form.processing}>
                    {mode === 'create' ? 'Add inspector' : 'Save changes'}
                </Button>
                <Button variant="outline" asChild>
                    <Link href="/inspectors">Cancel</Link>
                </Button>
            </div>
        </form>
    );
}
