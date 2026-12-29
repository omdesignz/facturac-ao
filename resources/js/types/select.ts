export interface SelectOption<V extends string | number = string> {
    value: V;
    label: string;
    /** Optional short form for the collapsed button in a compact row or narrow field. */
    compactLabel?: string;
    /** Optional second line, shown muted under the label. */
    hint?: string;
    disabled?: boolean;
}
