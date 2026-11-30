// Compile-only negative fixtures. Keep included by the strict application tsconfig.
import type { BookDetail, BookList, EventDetail, PageDetail, PersonList, PublicAsset, RichValue, SharedProps } from './generated'

declare const book: BookDetail
declare const event: EventDetail
declare const page: PageDetail
declare const person: PersonList
declare const asset: PublicAsset
declare const rich: RichValue
declare const shell: SharedProps

const exactLargeId: BookList['id'] = '9007199254740993'
const zero: BookList['aspektPriceCents'] = '0'
const absent: BookList['aspektPriceCents'] = null
const blankLanguage: BookList['language'] = ''
const richShape: RichValue = { html: '', policy: 'opaque-server-policy' }

// @ts-expect-error Raw diagnostics are not public rich-render values.
const extraRich: RichValue = { ...rich, issues: [] }
// @ts-expect-error Decimal transport cannot silently become a JS number.
const numericMoney: BookDetail = { ...book, aspektPriceCents: 9007199254740992 }
// @ts-expect-error Fractional decimal literals do not satisfy integer-string transport.
const fractionalMoney: BookDetail = { ...book, commonPriceCents: '1.5' }
// @ts-expect-error Lists cannot acquire detail bodies.
const extraList: BookList = { id: '1', title: '', subtitle: null, url: null, language: '', teaser: null, image: null, authors: null, isProduct: false, isEbook: false, aspektPriceCents: null, body: rich }
// @ts-expect-error Person teaser is required nonnull.
const nullPerson: PersonList = { ...person, teaser: null }
// @ts-expect-error Page SK body is nonnull even when EN is unavailable.
const nullPage: PageDetail = { ...page, bodySk: null }
// @ts-expect-error Event occurrence is separate nullable date/time, not a numeric timestamp.
const timestampEvent: EventDetail = { ...event, dateStart: 123 }
// @ts-expect-error Private media keys must never enter approved public assets.
const extraAsset: PublicAsset = { ...asset, key: 'private' }
// @ts-expect-error Asset bytes remain decimal strings.
const numericBytes: PublicAsset = { ...asset, bytes: 100 }
// @ts-expect-error Existing shared shell props remain strict.
const shellDrift: SharedProps = { ...shell, locale: '' }

void [exactLargeId, zero, absent, blankLanguage, richShape, extraRich, numericMoney, fractionalMoney, extraList, nullPerson, nullPage, timestampEvent, extraAsset, numericBytes, shellDrift]
