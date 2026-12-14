import { useId } from 'react'
import type { InputHTMLAttributes } from 'react'

type Props = Omit<InputHTMLAttributes<HTMLInputElement>, 'id'> & {
  label: string
  hint?: string
  error?: string
}

/** Champ de formulaire : libellé lié au champ, astuce et erreur annoncées par aria-describedby. */
export default function Field({ label, hint, error, ...input }: Props) {
  const id = useId()
  const describedBy = [hint ? `${id}-hint` : '', error ? `${id}-error` : ''].filter(Boolean).join(' ')

  return (
    <div className="field">
      <label htmlFor={id}>{label}</label>
      <input id={id} aria-describedby={describedBy || undefined} aria-invalid={error ? true : undefined} {...input} />
      {hint && <small id={`${id}-hint`}>{hint}</small>}
      {error && <em id={`${id}-error`} className="field-error">{error}</em>}
    </div>
  )
}
