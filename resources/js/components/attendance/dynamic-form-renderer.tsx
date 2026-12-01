import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { CustomFieldDefinition, PolicyLeaveRequestType } from '@/types';

export type DynamicFormValues = Record<
    string,
    string | number | boolean | null
>;

export function filterCustomFieldsByRequestType(
    fields: CustomFieldDefinition[],
    requestType?: PolicyLeaveRequestType | 'all',
): CustomFieldDefinition[] {
    if (!requestType || requestType === 'all') {
        return fields;
    }

    return fields.filter((field) => {
        const scopedTypes = field.request_types ?? [];

        return scopedTypes.length === 0 || scopedTypes.includes(requestType);
    });
}

type DynamicFormRendererProps = {
    fields: CustomFieldDefinition[];
    values: DynamicFormValues;
    errors?: Record<string, string | undefined>;
    disabled?: boolean;
    idPrefix?: string;
    onChange: (key: string, value: string | number | boolean | null) => void;
};

export function DynamicFormRenderer({
    fields,
    values,
    errors = {},
    disabled = false,
    idPrefix = 'dynamic-field',
    onChange,
}: DynamicFormRendererProps) {
    if (fields.length === 0) {
        return (
            <div className="rounded-md border border-dashed bg-muted/20 px-4 py-6 text-center text-xs text-muted-foreground">
                Belum ada field kustom yang dikonfigurasi. Tambahkan field atau
                pilih template di sebelah kiri untuk melihat pratinjau formulir.
            </div>
        );
    }

    return (
        <div className="space-y-4">
            {fields.map((field) => {
                const inputId = `${idPrefix}-${field.key}`;
                const rawValue = values[field.key];
                const stringValue =
                    typeof rawValue === 'string'
                        ? rawValue
                        : typeof rawValue === 'number'
                          ? String(rawValue)
                          : '';
                const boolValue = rawValue === true;
                const errorMessage = errors[field.key];

                return (
                    <div key={field.key} className="space-y-1.5">
                        {field.type !== 'checkbox' && (
                            <Label htmlFor={inputId}>
                                <span>{field.label}</span>
                                {field.required && (
                                    <span
                                        className="ml-0.5 text-destructive"
                                        aria-hidden="true"
                                    >
                                        *
                                    </span>
                                )}
                            </Label>
                        )}

                        {field.type === 'text' && (
                            <Input
                                id={inputId}
                                type="text"
                                value={stringValue}
                                placeholder={field.placeholder ?? ''}
                                maxLength={
                                    field.validation.max_length ?? undefined
                                }
                                required={field.required}
                                disabled={disabled}
                                onChange={(event) =>
                                    onChange(field.key, event.target.value)
                                }
                            />
                        )}

                        {field.type === 'textarea' && (
                            <textarea
                                id={inputId}
                                rows={3}
                                value={stringValue}
                                placeholder={field.placeholder ?? ''}
                                maxLength={
                                    field.validation.max_length ?? undefined
                                }
                                required={field.required}
                                disabled={disabled}
                                onChange={(event) =>
                                    onChange(field.key, event.target.value)
                                }
                                className="flex min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50"
                            />
                        )}

                        {field.type === 'number' && (
                            <Input
                                id={inputId}
                                type="number"
                                value={stringValue}
                                placeholder={field.placeholder ?? ''}
                                min={field.validation.min ?? undefined}
                                max={field.validation.max ?? undefined}
                                required={field.required}
                                disabled={disabled}
                                onChange={(event) =>
                                    onChange(
                                        field.key,
                                        event.target.value === ''
                                            ? null
                                            : Number(event.target.value),
                                    )
                                }
                            />
                        )}

                        {field.type === 'date' && (
                            <Input
                                id={inputId}
                                type="date"
                                value={stringValue}
                                required={field.required}
                                disabled={disabled}
                                onChange={(event) =>
                                    onChange(field.key, event.target.value)
                                }
                            />
                        )}

                        {field.type === 'select' && (
                            <Select
                                value={stringValue}
                                disabled={disabled}
                                onValueChange={(nextValue) =>
                                    onChange(field.key, nextValue)
                                }
                            >
                                <SelectTrigger id={inputId} className="w-full">
                                    <SelectValue
                                        placeholder={
                                            field.placeholder ??
                                            `Pilih ${field.label.toLowerCase()}`
                                        }
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {field.options.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}

                        {field.type === 'checkbox' && (
                            <div className="flex items-center gap-2.5 pt-1">
                                <Checkbox
                                    id={inputId}
                                    checked={boolValue}
                                    disabled={disabled}
                                    onCheckedChange={(checked) =>
                                        onChange(field.key, checked === true)
                                    }
                                />
                                <Label
                                    htmlFor={inputId}
                                    className="cursor-pointer font-normal"
                                >
                                    {field.label}
                                    {field.required && (
                                        <span
                                            className="ml-0.5 text-destructive"
                                            aria-hidden="true"
                                        >
                                            *
                                        </span>
                                    )}
                                </Label>
                            </div>
                        )}

                        {field.type === 'file' && (
                            <Input
                                id={inputId}
                                type="file"
                                disabled={disabled}
                                onChange={(event) => {
                                    const file = event.target.files?.[0];
                                    onChange(
                                        field.key,
                                        file ? file.name : null,
                                    );
                                }}
                            />
                        )}

                        {field.help_text && (
                            <p className="text-xs text-muted-foreground">
                                {field.help_text}
                            </p>
                        )}

                        <InputError message={errorMessage} />
                    </div>
                );
            })}
        </div>
    );
}
