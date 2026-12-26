const special: Record<string, string> = {
  signed_form: 'Signed form', delivery: 'Work delivered', acquisition: 'Sales commission', adjustment: 'Correction',
  mpesa: 'M-Pesa', whatsapp: 'WhatsApp', sop: 'SOP', cv: 'CV', todo: 'To do', tiktok: 'TikTok', linkedin: 'LinkedIn', youtube: 'YouTube', google_business: 'Google Business Profile', google_search: 'Google search', google_ads: 'Google Ads', behind_scenes: 'Behind the scenes', qr_code: 'QR code', social_media: 'Other social media', supervisor: 'Owner with a supervisor', manager: 'Employed manager', chair_rental: 'Chair or workstation rental', mobile: 'Mobile or home-based', commission: 'Staff on commission', mixed: 'A mix of these', no_show: 'No show', in_person: 'In person', other: 'Other',
  privacy_notice: 'Privacy notice given', marketing_email: 'News and offers by email', marketing_phone: 'News and offers by phone or WhatsApp', testimonials: 'Name and photos in testimonials', future_roles: 'Considered for future roles', fieldwork_location: 'Location at check-in and check-out',
  access: 'See their data', correction: 'Correct their data', deletion: 'Delete their data', objection: 'Object to a use', restriction: 'Restrict a use', portability: 'Move their data',
}
export const label = (v?: string | null) => (v ? special[v] ?? v.charAt(0).toUpperCase() + v.slice(1).replaceAll('_', ' ') : 'Not set')

export const kes = (v?: number | null) => {
  const n = Math.round(Number(v ?? 0) * 100) / 100
  return 'KES\u00a0' + new Intl.NumberFormat('en-KE', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }).format(n)
}
export const kesShort = (v?: number | null) =>
  'KES\u00a0' + new Intl.NumberFormat('en-KE', { notation: 'compact', maximumFractionDigits: 2 }).format(Number(v ?? 0))

const zone = { timeZone: 'Africa/Nairobi' }
// Date-only values are calendar days, so they are read as noon to avoid shifting a day.
const parse = (v: string) => new Date(v.length === 10 ? v + 'T12:00:00+03:00' : v)
export const date = (v?: string | null) => (v ? parse(v).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', ...zone }).replaceAll(' ', '\u00a0') : 'Not set')
export const dateTime = (v?: string | null) =>
  v ? parse(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', ...zone }) : 'Not set'
export const time = (v?: string | null) => (v ? parse(v).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', ...zone }) : '')
export const day = (v: string) => parse(v).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', ...zone })
/** For date and time inputs, which have no time zone of their own. */
export const localInput = (v?: string | null) => (v ? parse(v).toLocaleString('sv-SE', zone).slice(0, 16).replace(' ', 'T') : '')
export const addDays = (d: string, n: number) => new Date(new Date(d + 'T12:00:00Z').getTime() + n * 864e5).toISOString().slice(0, 10)
export const month = (v: string) => parse(v + '-15').toLocaleDateString('en-GB', { month: 'short', ...zone })
export const today = () => new Date().toLocaleDateString('en-CA', zone)
export const isPast = (v?: string | null) => !!v && v.slice(0, 10) < today()
export const fileSize = (b: number) => (b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB')
export const progress = (r: { progress_avg?: string | number | null }) => Math.round(Number(r.progress_avg ?? 0))

export const options = (keys: string[]) => keys.map(k => ({ value: k, label: label(k) }))
export const byId = (rows?: { id: number; name: string }[]) => (rows ?? []).map(r => ({ value: String(r.id), label: r.name }))

const named = (o: Record<string, string>) => Object.entries(o).map(([value, label]) => ({ value, label }))
export const nameOf = (list: { value: string; label: string }[], v?: string | null) => list.find(o => o.value === v)?.label

export const LISTS = {
  clientCategory: options(['salon', 'spa', 'barbershop', 'beauty_clinic', 'nail_studio', 'beauty_academy', 'beauty_investor']).concat({ value: 'other', label: 'Other business' }),
  clientStatus: options(['prospect', 'lead', 'onboarding', 'active', 'inactive', 'completed', 'suspended']),
  source: options(['website', 'instagram', 'tiktok', 'facebook', 'linkedin', 'google', 'whatsapp', 'phone', 'qr_code', 'social_media', 'referral', 'event', 'direct_marketing', 'field_visit', 'other']),
  stage: options(['new_enquiry', 'contacted', 'consultation_scheduled', 'consultation_completed', 'assessment_required', 'proposal_prepared', 'proposal_sent', 'negotiation', 'won', 'lost']),
  priority: options(['low', 'medium', 'high', 'urgent']),
  projectStatus: options(['draft', 'pending_approval', 'approved', 'not_started', 'in_progress', 'under_review', 'on_hold', 'completed', 'cancelled']),
  taskStatus: options(['todo', 'in_progress', 'review', 'done']),
  interaction: options(['note', 'call', 'email', 'whatsapp', 'meeting']),
  channel: options(['in_person', 'phone', 'video', 'whatsapp']),
  method: options(['mpesa', 'bank_transfer', 'cash', 'card', 'other']),
  availability: options(['available', 'partially_available', 'assigned', 'unavailable', 'suspended']),
  document: options(['client_contract', 'proposal', 'business_assessment', 'consultant_agreement', 'project_report', 'sop', 'training_material', 'invoice', 'recruitment_document', 'certificate', 'business_plan', 'cv', 'identification', 'tax_compliance', 'finance_record', 'other']),
  earningKind: named({ delivery: 'Work delivered', acquisition: 'Sales commission', referral: 'Referral', performance: 'Performance', retainer: 'Retainer', transport: 'Transport', communication: 'Communication', reimbursement: 'Reimbursement', adjustment: 'Correction' }),
  expense: options(['salaries', 'marketing', 'transport', 'administration', 'rent', 'equipment', 'software', 'training_materials', 'professional_fees', 'bank_charges', 'referral', 'other']),
  residency: named({ resident: 'Resident in Kenya', eac: 'Citizen of another East African Community state', non_resident: 'Not resident in Kenya' }),
  engagementType: options(['consultancy', 'training', 'management', 'technical']),
  model: options(['employed_staff', 'commission', 'chair_rental', 'mixed', 'franchise', 'mobile']),
  price: options(['budget', 'mid_range', 'premium', 'luxury']),
  revenue: named({ under_100k: 'Under KES 100,000', '100k_500k': 'KES 100,000 to 500,000', '500k_1m': 'KES 500,000 to 1 million', '1m_3m': 'KES 1 to 3 million', over_3m: 'Over KES 3 million' }),
  investment: named({ under_500k: 'Under KES 500,000', '500k_2m': 'KES 500,000 to 2 million', '2m_5m': 'KES 2 to 5 million', '5m_15m': 'KES 5 to 15 million', over_15m: 'Over KES 15 million' }),
  management: options(['owner_only', 'supervisor', 'manager', 'management_team']),
  maturity: named({ no_procedures: 'Nothing written down', some_procedures: 'Some procedures written', most_procedures: 'Most procedures written and followed', full_procedures: 'Everything written, followed and reviewed' }),
  audience: named({ technical: 'Technical staff', contractors: 'Staff and independent contractors', managers: 'Managers and receptionists', owners: 'Business owners', consultants: 'Consultants and trainers' }),
  trainingMode: named({ on_site: 'In person', online: 'Online', blended: 'In person and online' }),
  trainingStatus: options(['planned', 'completed', 'cancelled']),
  courseStatus: named({ draft: 'Draft', published: 'Published', retired: 'Retired' }),
  referrerType: named({ client: 'Client', consultant: 'Consultant', staff: 'Member of staff', professional: 'Industry professional', partner: 'Business partner', ambassador: 'Brand ambassador' }),
  rewardStage: named({ open: 'Still an enquiry', won: 'No agreement yet', waiting: 'Client still paying', ready: 'To approve', approved: 'To pay', paid: 'Paid', refused: 'Refused', lost: 'Enquiry lost' }),
  followReason: named({ renewal: 'Package renewal', quiet: 'Not heard from', low_rating: 'Low rating', complaint: 'Open complaint', service: 'Offer another service', referral: 'Ask for a referral', other: 'Other' }),
  followOutcome: named({ renewed: 'Renewed', interested: 'Interested', resolved: 'Problem solved', not_interested: 'Not interested', no_answer: 'No answer' }),
  benefitKind: named({ training: 'Discounted training', consultation: 'Free consultation', discount: 'Discount', other: 'Other' }),
  channels: options(['instagram', 'tiktok', 'facebook', 'linkedin', 'youtube', 'whatsapp', 'google_business', 'google_search', 'google_ads', 'website', 'email']),
  contentKind: options(['post', 'story', 'reel', 'video', 'article', 'advert', 'profile_update', 'engagement']),
  contentTopic: options(['educational', 'promotional', 'testimonial', 'behind_scenes', 'other']),
  contentStatus: named({ draft: 'Draft', waiting: 'Waiting for approval', changes: 'Changes wanted', approved: 'Approved', published: 'Published', skipped: 'Skipped' }),
  feeUnit: options(['hour', 'session', 'day', 'month', 'project']),
  visitStatus: named({ draft: 'Draft', awaiting_client: 'Waiting for client', confirmed: 'Confirmed', reschedule_requested: 'Wants another time', declined: 'Declined', in_progress: 'In progress', report_due: 'Report due', submitted: 'Report to check', returned: 'Report sent back', verified: 'Waiting for client approval', approved: 'Approved by client', disputed: 'Not accepted', validated: 'Validated', reconciled: 'Reconciled', missed: 'Missed', cancelled: 'Cancelled' }),
  packageItem: named({ management_visit: 'Management visits', virtual_meeting: 'Online meetings', coaching: 'Coaching sessions', training: 'Training sessions', document: 'Documents' }),
  complaintKind: options(['incomplete_work', 'quality', 'conduct', 'scheduling', 'billing', 'incident', 'other']),
  complaintStatus: options(['open', 'in_progress', 'resolved']),
  severity: options(['low', 'medium', 'high']),
  assessment: options(['people', 'systems', 'growth', 'client_experience']),
  consent: options(['privacy_notice', 'marketing_email', 'marketing_phone', 'testimonials', 'future_roles', 'fieldwork_location']),
  consentChannel: options(['in_person', 'phone', 'email', 'whatsapp', 'website', 'signed_form']),
  dataRequest: options(['access', 'correction', 'deletion', 'objection', 'restriction', 'portability']),
  dataRequestStatus: options(['open', 'completed', 'refused']),
  county: ['Baringo', 'Bomet', 'Bungoma', 'Busia', 'Elgeyo-Marakwet', 'Embu', 'Garissa', 'Homa Bay', 'Isiolo', 'Kajiado', 'Kakamega', 'Kericho', 'Kiambu', 'Kilifi', 'Kirinyaga', 'Kisii', 'Kisumu', 'Kitui', 'Kwale', 'Laikipia', 'Lamu', 'Machakos', 'Makueni', 'Mandera', 'Marsabit', 'Meru', 'Migori', 'Mombasa', "Murang'a", 'Nairobi', 'Nakuru', 'Nandi', 'Narok', 'Nyamira', 'Nyandarua', 'Nyeri', 'Samburu', 'Siaya', 'Taita-Taveta', 'Tana River', 'Tharaka-Nithi', 'Trans Nzoia', 'Turkana', 'Uasin Gishu', 'Vihiga', 'Wajir', 'West Pokot'].map(c => ({ value: c, label: c })),
}
