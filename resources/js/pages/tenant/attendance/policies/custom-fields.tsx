import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    Check,
    Copy,
    Eye,
    FileJson,
    ListPlus,
    Plus,
    RotateCcw,
    Save,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    DynamicFormRenderer,
    filterCustomFieldsByRequestType,
    type DynamicFormValues,
} from '@/components/attendance/dynamic-form-renderer';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import { index as policiesIndexRoute } from '@/routes/tenant/policies';
import {
    reset as resetCustomFieldsRoute,
    update as updateCustomFieldsRoute,
} from '@/routes/tenant/policies/custom-fields';
import type {
    CustomFieldDefinition,
    CustomFieldOption,
    CustomFieldPreset,
    CustomFieldSchemaEditorData,
    CustomFieldType,
    PolicyLeaveRequestType,
} from '@/types';

type Props = {
    editor: CustomFieldSchemaEditorData;
};

type SchemaFormState = {
    fields: CustomFieldDefinition[];
};

function toSnakeKey(value: string): string {
    return value
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .replace(/^[0-9]+/, '');
}

function buildLiveJsonSchema(
    fields: CustomFieldDefinition[],
): Record<string, unknown> {
    const properties: Record<string, Record<string, unknown>> = {};
    const required: string[] = [];

    for (const field of fields) {
        if (field.key.trim() === '') {
            continue;
        }

        const prop: Record<string, unknown> = {
            title: field.label || field.key,
        };

        if (field.help_text && field.help_text.trim() !== '') {
            prop.description = field.help_text;
        }

        if (field.type === 'number') {
            prop.type = 'number';
            if (field.validation.min !== null) {
                prop.minimum = field.validation.min;
            }
            if (field.validation.max !== null) {
                prop.maximum = field.validation.max;
            }
        } else if (field.type === 'checkbox') {
            prop.type = 'boolean';
        } else if (field.type === 'date') {
            prop.type = 'string';
            prop.format = 'date';
        } else if (field.type === 'select') {
            prop.type = 'string';
            prop.enum = field.options
                .map((opt) => opt.value)
                .filter((val) => val.trim() !== '');
        } else if (field.type === 'file') {
            prop.type = 'string';
            prop.contentMediaType = 'application/octet-stream';
        } else {
            prop.type = 'string';
            if (field.validation.max_length !== null) {
                prop.maxLength = field.validation.max_length;
            }
        }

        properties[field.key] = prop;

        if (field.required) {
            required.push(field.key);
        }
    }

    return {
        $schema: 'https://json-schema.org/draft/2020-12/schema',
        type: 'object',
        additionalProperties: false,
        properties,
        required,
    };
}

export default function CustomFieldSchemaEdit({ editor }: Props) {
    const { can } = usePermission();
    const canUpdate = can('policies.update');

    const form = useForm<SchemaFormState>({
        fields: editor.fields.map((field) => ({
            ...field,
            request_types: field.request_types ?? [],
            options: field.options.map((opt) => ({ ...opt })),
            validation: { ...field.validation },
        })),
    });

    const [previewTab, setPreviewTab] = useState<'form' | 'schema'>('form');
    const [previewRequestType, setPreviewRequestType] = useState<
        'all' | PolicyLeaveRequestType
    >('all');
    const [previewValues, setPreviewValues] = useState<DynamicFormValues>({});
    const [previewErrors, setPreviewErrors] = useState<
        Record<string, string | undefined>
    >({});
    const [previewValidFeedback, setPreviewValidFeedback] = useState<
        string | null
    >(null);
    const [copiedSchema, setCopiedSchema] = useState(false);

    const [resetDialogOpen, setResetDialogOpen] = useState(false);
    const [resetting, setResetting] = useState(false);

    const liveJsonSchema = useMemo(
        () => JSON.stringify(buildLiveJsonSchema(form.data.fields), null, 2),
        [form.data.fields],
    );

    const previewFields = useMemo(
        () =>
            filterCustomFieldsByRequestType(
                form.data.fields,
                previewRequestType,
            ),
        [form.data.fields, previewRequestType],
    );

    const requestTypeLabelMap = useMemo(
        () =>
            Object.fromEntries(
                editor.request_type_options.map((opt) => [
                    opt.value,
                    opt.label,
                ]),
            ),
        [editor.request_type_options],
    );

    const errorMap = form.errors as Record<string, string | undefined>;

    function addField() {
        const nextIndex = form.data.fields.length + 1;
        form.setData('fields', [
            ...form.data.fields,
            {
                key: `field_${nextIndex}`,
                label: `Field Tambahan ${nextIndex}`,
                type: 'text',
                required: false,
                request_types: [],
                placeholder: null,
                help_text: null,
                options: [],
                validation: { min: null, max: null, max_length: null },
                order: form.data.fields.length,
            },
        ]);
    }

    function applyPreset(preset: CustomFieldPreset) {
        form.clearErrors();
        form.setData(
            'fields',
            preset.fields.map((field, index) => ({
                ...field,
                request_types: field.request_types ?? [],
                options: field.options.map((opt) => ({ ...opt })),
                validation: { ...field.validation },
                order: index,
            })),
        );
        setPreviewValues({});
        setPreviewErrors({});
        setPreviewValidFeedback(null);
    }

    function toggleFieldRequestType(
        index: number,
        requestType: PolicyLeaveRequestType,
        checked: boolean,
    ) {
        const field = form.data.fields[index];
        if (!field) {
            return;
        }

        const current = field.request_types ?? [];
        const next = checked
            ? Array.from(new Set([...current, requestType]))
            : current.filter((item) => item !== requestType);

        updateField(index, { request_types: next });
    }

    function updateField(index: number, patch: Partial<CustomFieldDefinition>) {
        const next = form.data.fields.map((field, idx) =>
            idx === index ? { ...field, ...patch } : field,
        );
        form.setData('fields', next);
    }

    function updateFieldType(index: number, nextType: CustomFieldType) {
        const current = form.data.fields[index];
        if (!current) {
            return;
        }

        const nextOptions: CustomFieldOption[] =
            nextType === 'select' && current.options.length === 0
                ? [{ value: 'opsi_1', label: 'Opsi 1' }]
                : nextType === 'select'
                  ? current.options
                  : [];

        updateField(index, {
            type: nextType,
            options: nextOptions,
        });
    }

    function moveField(index: number, direction: -1 | 1) {
        const target = index + direction;
        if (target < 0 || target >= form.data.fields.length) {
            return;
        }

        const next = [...form.data.fields];
        const [moved] = next.splice(index, 1);
        next.splice(target, 0, moved);

        form.setData(
            'fields',
            next.map((item, idx) => ({ ...item, order: idx })),
        );
    }

    function removeField(index: number) {
        const next = form.data.fields
            .filter((_, idx) => idx !== index)
            .map((item, idx) => ({ ...item, order: idx }));
        form.setData('fields', next);
    }

    function addSelectOption(fieldIndex: number) {
        const field = form.data.fields[fieldIndex];
        if (!field) {
            return;
        }

        const count = field.options.length + 1;
        updateField(fieldIndex, {
            options: [
                ...field.options,
                { value: `opsi_${count}`, label: `Opsi ${count}` },
            ],
        });
    }

    function updateSelectOption(
        fieldIndex: number,
        optionIndex: number,
        patch: Partial<CustomFieldOption>,
    ) {
        const field = form.data.fields[fieldIndex];
        if (!field) {
            return;
        }

        const nextOptions = field.options.map((opt, idx) =>
            idx === optionIndex ? { ...opt, ...patch } : opt,
        );
        updateField(fieldIndex, { options: nextOptions });
    }

    function removeSelectOption(fieldIndex: number, optionIndex: number) {
        const field = form.data.fields[fieldIndex];
        if (!field || field.options.length <= 1) {
            return;
        }

        updateField(fieldIndex, {
            options: field.options.filter((_, idx) => idx !== optionIndex),
        });
    }

    function submitSchema(event: React.FormEvent) {
        event.preventDefault();

        if (!canUpdate || form.processing) {
            return;
        }

        form.put(updateCustomFieldsRoute.url(editor.policy.id), {
            preserveScroll: true,
        });
    }

    function confirmResetSchema() {
        if (!canUpdate || resetting) {
            return;
        }

        setResetting(true);
        router.delete(resetCustomFieldsRoute.url(editor.policy.id), {
            preserveScroll: true,
            onSuccess: () => {
                setResetDialogOpen(false);
                form.setData('fields', []);
                setPreviewValues({});
                setPreviewErrors({});
                setPreviewValidFeedback(null);
            },
            onFinish: () => setResetting(false),
        });
    }

    function handlePreviewSubmit(event: React.FormEvent) {
        event.preventDefault();
        const nextErrors: Record<string, string | undefined> = {};

        for (const field of previewFields) {
            const val = previewValues[field.key];
            const isEmpty =
                val === undefined ||
                val === null ||
                val === '' ||
                (field.type === 'checkbox' && val !== true);

            if (field.required && isEmpty) {
                nextErrors[field.key] = `Field "${field.label}" wajib diisi.`;
                continue;
            }

            if (field.type === 'number' && typeof val === 'number') {
                if (
                    field.validation.min !== null &&
                    val < field.validation.min
                ) {
                    nextErrors[field.key] =
                        `Nilai minimal ${field.validation.min}.`;
                } else if (
                    field.validation.max !== null &&
                    val > field.validation.max
                ) {
                    nextErrors[field.key] =
                        `Nilai maksimal ${field.validation.max}.`;
                }
            }
        }

        setPreviewErrors(nextErrors);

        if (Object.keys(nextErrors).length === 0) {
            setPreviewValidFeedback(
                'Simulasi validasi form berhasil. Seluruh input sesuai dengan skema JSON.',
            );
        } else {
            setPreviewValidFeedback(null);
        }
    }

    async function handleCopySchema() {
        try {
            await navigator.clipboard.writeText(liveJsonSchema);
            setCopiedSchema(true);
            setTimeout(() => setCopiedSchema(false), 1800);
        } catch {
            // Clipboard unavailable in insecure context.
        }
    }

    return (
        <>
            <Head title={`Form Izin Dinamis: ${editor.policy.name}`} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1.5">
                        <div className="flex items-center gap-2">
                            <Button
                                variant="ghost"
                                size="sm"
                                className="-ml-2 h-8 px-2 text-muted-foreground"
                                asChild
                            >
                                <Link href={policiesIndexRoute.url()}>
                                    <ArrowLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Kembali ke Kebijakan Presensi
                                </Link>
                            </Button>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Form Builder Izin Dinamis
                            </h1>
                            <Badge variant="outline">
                                {editor.policy.name}
                            </Badge>
                            {editor.policy.code && (
                                <Badge
                                    variant="secondary"
                                    className="font-mono"
                                >
                                    {editor.policy.code}
                                </Badge>
                            )}
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Susun field tambahan berbasis JSON Schema yang akan
                            tampil otomatis pada formulir pengajuan izin atau
                            dinas luar.
                        </p>
                    </div>

                    {canUpdate && (
                        <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={
                                    form.processing ||
                                    form.data.fields.length === 0
                                }
                                onClick={() => setResetDialogOpen(true)}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <RotateCcw
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                Kosongkan
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={form.processing}
                                onClick={addField}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <Plus className="size-4" aria-hidden="true" />
                                Tambah Field
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                disabled={form.processing}
                                onClick={submitSchema}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                {form.processing ? (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <Save
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                Simpan Skema
                            </Button>
                        </div>
                    )}
                </header>

                {canUpdate && (
                    <div className="flex flex-col gap-2 rounded-lg border bg-muted/25 p-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-0.5">
                            <p className="text-xs font-medium text-foreground">
                                Template Cepat Kebutuhan Izin
                            </p>
                            <p className="text-xs text-muted-foreground">
                                Terapkan struktur field standar instansi lalu
                                sesuaikan seperlunya.
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {editor.presets.map((preset) => (
                                <Button
                                    key={preset.key}
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => applyPreset(preset)}
                                    className="min-h-9 text-xs"
                                >
                                    {preset.label}
                                </Button>
                            ))}
                        </div>
                    </div>
                )}

                <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_420px]">
                    <form
                        onSubmit={submitSchema}
                        className="space-y-4"
                        aria-label="Daftar field kustom"
                    >
                        {errorMap.fields && (
                            <Alert variant="destructive">
                                <AlertCircle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertDescription>
                                    {errorMap.fields}
                                </AlertDescription>
                            </Alert>
                        )}

                        {form.data.fields.length === 0 ? (
                            <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                                <ListPlus
                                    className="mb-3 size-8 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <h2 className="text-base font-semibold">
                                    Belum ada field kustom pada kebijakan ini
                                </h2>
                                <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                    Tambahkan field seperti nomor SPT, tanggal
                                    surat dokter, atau lampiran berkas.
                                </p>
                                {canUpdate && (
                                    <Button
                                        type="button"
                                        onClick={addField}
                                        className="mt-4 min-h-11 sm:min-h-9"
                                    >
                                        <Plus
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        Tambah Field Pertama
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <div className="space-y-3">
                                {form.data.fields.map((field, index) => (
                                    <div
                                        key={`builder-field-${index}`}
                                        className="space-y-4 rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge
                                                    variant="secondary"
                                                    className="tabular-nums"
                                                >
                                                    #{index + 1}
                                                </Badge>
                                                <span className="text-sm font-medium">
                                                    {field.label ||
                                                        'Field Tanpa Nama'}
                                                </span>
                                                <span className="font-mono text-xs text-muted-foreground">
                                                    {field.key}
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className="text-[11px]"
                                                >
                                                    {(field.request_types ?? [])
                                                        .length === 0
                                                        ? 'Semua Jenis'
                                                        : (
                                                              field.request_types ??
                                                              []
                                                          )
                                                              .map(
                                                                  (reqType) =>
                                                                      requestTypeLabelMap[
                                                                          reqType
                                                                      ] ??
                                                                      reqType,
                                                              )
                                                              .join(', ')}
                                                </Badge>
                                            </div>

                                            {canUpdate && (
                                                <div className="flex items-center gap-1">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        disabled={index === 0}
                                                        onClick={() =>
                                                            moveField(index, -1)
                                                        }
                                                        aria-label={`Naikkan urutan field ${field.label}`}
                                                        className="size-8"
                                                    >
                                                        <ArrowUp
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        disabled={
                                                            index ===
                                                            form.data.fields
                                                                .length -
                                                                1
                                                        }
                                                        onClick={() =>
                                                            moveField(index, 1)
                                                        }
                                                        aria-label={`Turunkan urutan field ${field.label}`}
                                                        className="size-8"
                                                    >
                                                        <ArrowDown
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        onClick={() =>
                                                            removeField(index)
                                                        }
                                                        aria-label={`Hapus field ${field.label}`}
                                                        className="size-8 text-destructive hover:text-destructive"
                                                    >
                                                        <Trash2
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                    </Button>
                                                </div>
                                            )}
                                        </div>

                                        <div className="grid gap-3 sm:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`field-label-${index}`}
                                                >
                                                    Label Field
                                                </Label>
                                                <Input
                                                    id={`field-label-${index}`}
                                                    value={field.label}
                                                    disabled={!canUpdate}
                                                    onChange={(event) => {
                                                        const nextLabel =
                                                            event.target.value;
                                                        const generatedKey =
                                                            toSnakeKey(
                                                                nextLabel,
                                                            );
                                                        const shouldAutoKey =
                                                            field.key.startsWith(
                                                                'field_',
                                                            ) ||
                                                            field.key ===
                                                                toSnakeKey(
                                                                    field.label,
                                                                );
                                                        updateField(index, {
                                                            label: nextLabel,
                                                            ...(shouldAutoKey &&
                                                            generatedKey !== ''
                                                                ? {
                                                                      key: generatedKey,
                                                                  }
                                                                : {}),
                                                        });
                                                    }}
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `fields.${index}.label`
                                                        ]
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`field-key-${index}`}
                                                >
                                                    Kunci JSON (`snake_case`)
                                                </Label>
                                                <Input
                                                    id={`field-key-${index}`}
                                                    value={field.key}
                                                    disabled={!canUpdate}
                                                    onChange={(event) =>
                                                        updateField(index, {
                                                            key: event.target
                                                                .value,
                                                        })
                                                    }
                                                    className="font-mono text-xs"
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `fields.${index}.key`
                                                        ]
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`field-type-${index}`}
                                                >
                                                    Tipe Input
                                                </Label>
                                                <Select
                                                    value={field.type}
                                                    disabled={!canUpdate}
                                                    onValueChange={(value) =>
                                                        updateFieldType(
                                                            index,
                                                            value as CustomFieldType,
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`field-type-${index}`}
                                                        className="w-full"
                                                    >
                                                        <SelectValue placeholder="Pilih tipe" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {editor.field_type_options.map(
                                                            (option) => (
                                                                <SelectItem
                                                                    key={
                                                                        option.value
                                                                    }
                                                                    value={
                                                                        option.value
                                                                    }
                                                                >
                                                                    {
                                                                        option.label
                                                                    }
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`field-placeholder-${index}`}
                                                >
                                                    Placeholder (Opsional)
                                                </Label>
                                                <Input
                                                    id={`field-placeholder-${index}`}
                                                    value={
                                                        field.placeholder ?? ''
                                                    }
                                                    disabled={!canUpdate}
                                                    onChange={(event) =>
                                                        updateField(index, {
                                                            placeholder:
                                                                event.target
                                                                    .value ||
                                                                null,
                                                        })
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`field-help-${index}`}
                                                >
                                                    Teks Bantuan (Opsional)
                                                </Label>
                                                <Input
                                                    id={`field-help-${index}`}
                                                    value={
                                                        field.help_text ?? ''
                                                    }
                                                    disabled={!canUpdate}
                                                    onChange={(event) =>
                                                        updateField(index, {
                                                            help_text:
                                                                event.target
                                                                    .value ||
                                                                null,
                                                        })
                                                    }
                                                />
                                            </div>
                                        </div>

                                        {field.type === 'number' && (
                                            <div className="grid gap-3 rounded-md border bg-muted/20 p-3 sm:grid-cols-2">
                                                <div className="space-y-1.5">
                                                    <Label
                                                        htmlFor={`field-min-${index}`}
                                                    >
                                                        Nilai Minimum
                                                    </Label>
                                                    <Input
                                                        id={`field-min-${index}`}
                                                        type="number"
                                                        disabled={!canUpdate}
                                                        value={
                                                            field.validation
                                                                .min ?? ''
                                                        }
                                                        onChange={(event) =>
                                                            updateField(index, {
                                                                validation: {
                                                                    ...field.validation,
                                                                    min:
                                                                        event
                                                                            .target
                                                                            .value ===
                                                                        ''
                                                                            ? null
                                                                            : Number(
                                                                                  event
                                                                                      .target
                                                                                      .value,
                                                                              ),
                                                                },
                                                            })
                                                        }
                                                    />
                                                </div>

                                                <div className="space-y-1.5">
                                                    <Label
                                                        htmlFor={`field-max-${index}`}
                                                    >
                                                        Nilai Maksimum
                                                    </Label>
                                                    <Input
                                                        id={`field-max-${index}`}
                                                        type="number"
                                                        disabled={!canUpdate}
                                                        value={
                                                            field.validation
                                                                .max ?? ''
                                                        }
                                                        onChange={(event) =>
                                                            updateField(index, {
                                                                validation: {
                                                                    ...field.validation,
                                                                    max:
                                                                        event
                                                                            .target
                                                                            .value ===
                                                                        ''
                                                                            ? null
                                                                            : Number(
                                                                                  event
                                                                                      .target
                                                                                      .value,
                                                                              ),
                                                                },
                                                            })
                                                        }
                                                    />
                                                    <InputError
                                                        message={
                                                            errorMap[
                                                                `fields.${index}.validation.max`
                                                            ]
                                                        }
                                                    />
                                                </div>
                                            </div>
                                        )}

                                        {field.type === 'select' && (
                                            <div className="space-y-2.5 rounded-md border bg-muted/20 p-3">
                                                <div className="flex items-center justify-between">
                                                    <Label>
                                                        Daftar Opsi Dropdown
                                                    </Label>
                                                    {canUpdate && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                addSelectOption(
                                                                    index,
                                                                )
                                                            }
                                                        >
                                                            <Plus
                                                                className="size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                            Tambah Opsi
                                                        </Button>
                                                    )}
                                                </div>
                                                <div className="space-y-2">
                                                    {field.options.map(
                                                        (opt, optIdx) => (
                                                            <div
                                                                key={`opt-${index}-${optIdx}`}
                                                                className="grid items-center gap-2 sm:grid-cols-[1fr_1fr_auto]"
                                                            >
                                                                <Input
                                                                    aria-label={`Nilai opsi ${optIdx + 1}`}
                                                                    value={
                                                                        opt.value
                                                                    }
                                                                    disabled={
                                                                        !canUpdate
                                                                    }
                                                                    placeholder="Nilai (value)"
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        updateSelectOption(
                                                                            index,
                                                                            optIdx,
                                                                            {
                                                                                value: event
                                                                                    .target
                                                                                    .value,
                                                                            },
                                                                        )
                                                                    }
                                                                    className="font-mono text-xs"
                                                                />
                                                                <Input
                                                                    aria-label={`Label opsi ${optIdx + 1}`}
                                                                    value={
                                                                        opt.label
                                                                    }
                                                                    disabled={
                                                                        !canUpdate
                                                                    }
                                                                    placeholder="Label tampil"
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        updateSelectOption(
                                                                            index,
                                                                            optIdx,
                                                                            {
                                                                                label: event
                                                                                    .target
                                                                                    .value,
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                                {canUpdate && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        disabled={
                                                                            field
                                                                                .options
                                                                                .length <=
                                                                            1
                                                                        }
                                                                        onClick={() =>
                                                                            removeSelectOption(
                                                                                index,
                                                                                optIdx,
                                                                            )
                                                                        }
                                                                        aria-label={`Hapus opsi ${opt.label}`}
                                                                        className="size-8"
                                                                    >
                                                                        <Trash2
                                                                            className="size-4"
                                                                            aria-hidden="true"
                                                                        />
                                                                    </Button>
                                                                )}
                                                            </div>
                                                        ),
                                                    )}
                                                </div>
                                                <InputError
                                                    message={
                                                        errorMap[
                                                            `fields.${index}.options`
                                                        ]
                                                    }
                                                />
                                            </div>
                                        )}

                                        <div className="space-y-3 pt-1">
                                            <div className="space-y-2 rounded-md border bg-muted/20 p-3">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <Label className="text-xs font-medium">
                                                        Berlaku untuk Jenis
                                                        Pengajuan
                                                    </Label>
                                                    <span className="text-[11px] text-muted-foreground">
                                                        Kosongkan semua centang
                                                        agar tampil di seluruh
                                                        jenis
                                                    </span>
                                                </div>
                                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                                    {editor.request_type_options.map(
                                                        (option) => {
                                                            const checked = (
                                                                field.request_types ??
                                                                []
                                                            ).includes(
                                                                option.value,
                                                            );
                                                            return (
                                                                <label
                                                                    key={`${index}-req-${option.value}`}
                                                                    className="flex cursor-pointer items-center gap-2 rounded border bg-background px-2.5 py-1.5 text-xs"
                                                                >
                                                                    <Checkbox
                                                                        checked={
                                                                            checked
                                                                        }
                                                                        disabled={
                                                                            !canUpdate
                                                                        }
                                                                        onCheckedChange={(
                                                                            state,
                                                                        ) =>
                                                                            toggleFieldRequestType(
                                                                                index,
                                                                                option.value,
                                                                                state ===
                                                                                    true,
                                                                            )
                                                                        }
                                                                    />
                                                                    <span>
                                                                        {
                                                                            option.label
                                                                        }
                                                                    </span>
                                                                </label>
                                                            );
                                                        },
                                                    )}
                                                </div>
                                            </div>

                                            <div className="flex items-center gap-2">
                                                <Checkbox
                                                    id={`field-required-${index}`}
                                                    checked={field.required}
                                                    disabled={!canUpdate}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        updateField(index, {
                                                            required:
                                                                checked ===
                                                                true,
                                                        })
                                                    }
                                                />
                                                <Label
                                                    htmlFor={`field-required-${index}`}
                                                    className="cursor-pointer font-normal"
                                                >
                                                    Wajib diisi oleh pengaju
                                                    izin
                                                </Label>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </form>

                    <aside
                        aria-label="Pratinjau Form dan JSON Schema"
                        className="h-fit space-y-4 rounded-lg border bg-card p-4"
                    >
                        <div className="flex items-center justify-between gap-2 border-b pb-3">
                            <div
                                role="tablist"
                                aria-label="Mode pratinjau"
                                className="grid flex-1 grid-cols-2 gap-1 rounded-md border bg-muted/35 p-1"
                            >
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={previewTab === 'form'}
                                    onClick={() => setPreviewTab('form')}
                                    className={`flex min-h-8 items-center justify-center gap-1.5 rounded px-2 text-xs font-medium transition-colors ${
                                        previewTab === 'form'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    <Eye
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <span>Pratinjau Form</span>
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={previewTab === 'schema'}
                                    onClick={() => setPreviewTab('schema')}
                                    className={`flex min-h-8 items-center justify-center gap-1.5 rounded px-2 text-xs font-medium transition-colors ${
                                        previewTab === 'schema'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    <FileJson
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <span>JSON Schema</span>
                                </button>
                            </div>
                        </div>

                        {previewTab === 'form' ? (
                            <form
                                onSubmit={handlePreviewSubmit}
                                className="space-y-4"
                            >
                                <div className="space-y-1.5">
                                    <Label
                                        htmlFor="preview-request-type"
                                        className="text-xs"
                                    >
                                        Simulasi Jenis Pengajuan
                                    </Label>
                                    <Select
                                        value={previewRequestType}
                                        onValueChange={(value) => {
                                            setPreviewRequestType(
                                                value as
                                                    | 'all'
                                                    | PolicyLeaveRequestType,
                                            );
                                            setPreviewErrors({});
                                            setPreviewValidFeedback(null);
                                        }}
                                    >
                                        <SelectTrigger
                                            id="preview-request-type"
                                            className="w-full"
                                        >
                                            <SelectValue placeholder="Pilih jenis pengajuan" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                Semua Jenis Pengajuan
                                            </SelectItem>
                                            {editor.request_type_options.map(
                                                (option) => (
                                                    <SelectItem
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>

                                {form.data.fields.length > 0 &&
                                previewFields.length === 0 ? (
                                    <div className="rounded-md border border-dashed bg-muted/20 px-4 py-6 text-center text-xs text-muted-foreground">
                                        Tidak ada field tambahan untuk jenis
                                        pengajuan ini. Pegawai cukup mengisi
                                        formulir standar.
                                    </div>
                                ) : (
                                    <DynamicFormRenderer
                                        fields={previewFields}
                                        values={previewValues}
                                        errors={previewErrors}
                                        idPrefix="preview-field"
                                        onChange={(key, value) => {
                                            setPreviewValues((prev) => ({
                                                ...prev,
                                                [key]: value,
                                            }));
                                            setPreviewErrors((prev) => ({
                                                ...prev,
                                                [key]: undefined,
                                            }));
                                            setPreviewValidFeedback(null);
                                        }}
                                    />
                                )}

                                {previewValidFeedback && (
                                    <Alert>
                                        <Check
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertDescription>
                                            {previewValidFeedback}
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {previewFields.length > 0 && (
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        size="sm"
                                        className="w-full"
                                    >
                                        Uji Validasi Formulir
                                    </Button>
                                )}
                            </form>
                        ) : (
                            <div className="space-y-2.5">
                                <div className="flex items-center justify-between">
                                    <span className="text-xs text-muted-foreground tabular-nums">
                                        {form.data.fields.length} field
                                        terdefinisi
                                    </span>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={handleCopySchema}
                                    >
                                        {copiedSchema ? (
                                            <Check
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <Copy
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                        )}
                                        {copiedSchema
                                            ? 'Tersalin'
                                            : 'Salin JSON'}
                                    </Button>
                                </div>
                                <pre className="max-h-96 overflow-auto rounded-md border bg-muted/30 p-3 font-mono text-xs leading-relaxed">
                                    {liveJsonSchema}
                                </pre>
                            </div>
                        )}
                    </aside>
                </div>
            </div>

            <Dialog
                open={resetDialogOpen}
                onOpenChange={(open) => {
                    if (!resetting) {
                        setResetDialogOpen(open);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Kosongkan Skema Field Kustom</DialogTitle>
                        <DialogDescription>
                            Seluruh field tambahan pada kebijakan{' '}
                            <span className="font-medium text-foreground">
                                {editor.policy.name}
                            </span>{' '}
                            akan dihapus. Anda tetap dapat menambahkan field
                            baru kembali kapan saja.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setResetDialogOpen(false)}
                            disabled={resetting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmResetSchema}
                            disabled={resetting}
                        >
                            {resetting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Kosongkan Skema
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
