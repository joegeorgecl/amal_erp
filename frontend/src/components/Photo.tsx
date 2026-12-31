import { ImagePlus, Package, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { session } from '../lib/api'
import { useI18n } from '../lib/i18n'
import { Button } from './ui'

/** A product has the key of its picture. In the form it can also be a new picture that is not saved yet. */
const address = (photo: string) => (photo.startsWith('data:') ? photo : `/api/v1/photos/${session.shop}/${photo}`)

export function Photo({ photo, className = '' }: { photo?: string | null; className?: string }) {
  const [broken, setBroken] = useState<string>()
  return photo && broken !== photo
    ? <img src={address(photo)} alt="" loading="lazy" decoding="async" onError={() => setBroken(photo)} className={`bg-white object-contain ${className}`} />
    : <span aria-hidden className={`flex items-center justify-center bg-brand-soft text-brand/40 ${className}`}><Package className="size-2/5 max-h-8 max-w-8" /></span>
}

const SIZE = 480

/** Photos from a phone have several MB. This makes them about 30 KB, and leaves out where they were taken. */
async function shrink(file: File): Promise<string> {
  const picture = await createImageBitmap(file, { imageOrientation: 'from-image' })
  const scale = Math.min(1, SIZE / Math.max(picture.width, picture.height))
  const canvas = document.createElement('canvas')
  canvas.width = Math.max(1, Math.round(picture.width * scale))
  canvas.height = Math.max(1, Math.round(picture.height * scale))
  const pen = canvas.getContext('2d')!
  pen.fillStyle = '#fff'
  pen.fillRect(0, 0, canvas.width, canvas.height)
  pen.imageSmoothingQuality = 'high'
  pen.drawImage(picture, 0, 0, canvas.width, canvas.height)
  picture.close()
  const webp = canvas.toDataURL('image/webp', 0.8)
  return webp.startsWith('data:image/webp') ? webp : canvas.toDataURL('image/jpeg', 0.8) // Safari cannot write WebP
}

export function PhotoField({ value, onChange, error }: { value: string | null; onChange: (photo: string | null) => void; error?: string }) {
  const { t } = useI18n()
  const input = useRef<HTMLInputElement>(null)
  const [problem, setProblem] = useState(false)
  const choose = async (file?: File) => {
    if (!file) return
    setProblem(false)
    try { onChange(await shrink(file)) } catch { setProblem(true) }
  }
  const message = problem ? 'This picture cannot be used. Choose a JPG, PNG or WebP picture.' : error
  return (
    <div className="flex items-center gap-4 rounded-lg border border-slate-200 p-4" onDragOver={(e) => e.preventDefault()} onDrop={(e) => { e.preventDefault(); void choose(e.dataTransfer.files[0]) }}>
      <Photo photo={value} className="size-24 shrink-0 rounded-lg border border-slate-200" />
      <div className="min-w-0 space-y-2">
        <p className="text-sm font-semibold">{t('Photo')}</p>
        <p className="text-xs text-slate-500">{t('Shown on the POS, so staff find the product faster. Large pictures are made smaller for you.')}</p>
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => input.current?.click()}><ImagePlus size={16} /> {t(value ? 'Change photo' : 'Add photo')}</Button>
          {value && <Button variant="ghost" onClick={() => { setProblem(false); onChange(null) }}><Trash2 size={16} /> {t('Remove photo')}</Button>}
        </div>
        {message && <p role="alert" className="text-xs text-red-600">{t(message)}</p>}
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" aria-label={t('Photo')} onChange={(e) => { void choose(e.target.files?.[0]); e.target.value = '' }} />
      </div>
    </div>
  )
}
