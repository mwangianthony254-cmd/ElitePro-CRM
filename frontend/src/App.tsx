import { lazy, Suspense } from 'react'
import { Link, Navigate, Route, Routes, useLocation } from 'react-router-dom'
import { BriefcaseBusiness, ClipboardCheck, FileText, FolderKanban, Handshake, LayoutDashboard, Receipt, Settings as Cog, ShieldCheck, Store, Target, UserRoundCheck, Files, MapPinned, CalendarCheck, MessageSquareWarning, Banknote, Landmark, TrendingUp, Wallet, CreditCard, HandCoins, FileSignature, GraduationCap, BookOpen, HeartHandshake, ChartColumn, Megaphone, IdCard } from 'lucide-react'
import { useSession } from './lib/session'
import { Button, Page } from './lib/ui'
import { Shell } from './lib/shell'
import { Login, SetPassword, TwoFactorSetup } from './pages/Auth'

const Dashboard = lazy(() => import('./pages/Dashboard'))
const MyWork = lazy(() => import('./pages/MyWork'))
const Leads = lazy(() => import('./pages/Leads'))
const Clients = lazy(() => import('./pages/Clients'))
const ClientDetail = lazy(() => import('./pages/ClientDetail'))
const Assessments = lazy(() => import('./pages/Assessments'))
const AssessmentDetail = lazy(() => import('./pages/AssessmentDetail'))
const Engagements = lazy(() => import('./pages/Engagements'))
const Projects = lazy(() => import('./pages/Projects'))
const ProjectDetail = lazy(() => import('./pages/ProjectDetail'))
const Consultants = lazy(() => import('./pages/Consultants'))
const ConsultantDetail = lazy(() => import('./pages/ConsultantDetail'))
const Documents = lazy(() => import('./pages/Documents'))
const Finance = lazy(() => import('./pages/Finance'))
const Pay = lazy(() => import('./pages/Pay'))
const MyPay = lazy(() => import('./pages/MyPay'))
const Payroll = lazy(() => import('./pages/Payroll'))
const Tax = lazy(() => import('./pages/Tax'))
const Expenses = lazy(() => import('./pages/Expenses'))
const Profit = lazy(() => import('./pages/Profit'))
const Targets = lazy(() => import('./pages/Targets'))
const Privacy = lazy(() => import('./pages/Privacy'))
const Businesses = lazy(() => import('./pages/Businesses'))
const Visits = lazy(() => import('./pages/Visits'))
const VisitDetail = lazy(() => import('./pages/VisitDetail'))
const VisitLink = lazy(() => import('./pages/VisitLink'))
const Quotations = lazy(() => import('./pages/Quotations'))
const QuotationLink = lazy(() => import('./pages/QuotationLink'))
const ProjectLink = lazy(() => import('./pages/ProjectLink'))
const Quality = lazy(() => import('./pages/Quality'))
const Training = lazy(() => import('./pages/Training'))
const TrainingDetail = lazy(() => import('./pages/TrainingDetail'))
const CourseDetail = lazy(() => import('./pages/CourseDetail'))
const MyLearning = lazy(() => import('./pages/MyLearning'))
const TrainingLink = lazy(() => import('./pages/TrainingLink'))
const Retention = lazy(() => import('./pages/Retention'))
const Reports = lazy(() => import('./pages/Reports'))
const Placements = lazy(() => import('./pages/Placements'))
const Marketing = lazy(() => import('./pages/Marketing'))
const MarketingDetail = lazy(() => import('./pages/MarketingDetail'))
const MarketingLink = lazy(() => import('./pages/MarketingLink'))
const Join = lazy(() => import('./pages/Join'))
const Alerts = lazy(() => import('./pages/Alerts'))
const Settings = lazy(() => import('./pages/Settings'))

const NAV: [string, string, any, string[]][] = [
  ['/dashboard', 'Dashboard', LayoutDashboard, ['dashboard.view']], ['/reports', 'Reports', ChartColumn, ['reports.view']], ['/my-work', 'My work', BriefcaseBusiness, ['projects.contribute']], ['/visits', 'Visits', CalendarCheck, ['visits.view']], ['/my-pay', 'My earnings', Wallet, ['pay.own']],
  ['/leads', 'Leads and enquiries', Handshake, ['leads.view']], ['/businesses', 'Businesses', MapPinned, ['projects.view_all']], ['/clients', 'Clients', Store, ['clients.view']],
  ['/assessments', 'Assessments', ClipboardCheck, ['assessments.view']], ['/quotations', 'Quotations', FileSignature, ['quotations.view']], ['/engagements', 'Engagements', FileText, ['engagements.view']],
  ['/projects', 'Projects', FolderKanban, ['projects.view']], ['/consultants', 'Consultants', UserRoundCheck, ['consultants.view']],
  ['/training', 'Training', GraduationCap, ['training.view']], ['/my-learning', 'My learning', BookOpen, ['training.deliver']], ['/marketing', 'Digital marketing', Megaphone, ['marketing.view']], ['/placements', 'Placements', IdCard, ['projects.manage']], ['/retention', 'Client retention', HeartHandshake, ['loyalty.view']],
  ['/quality', 'Quality', MessageSquareWarning, ['complaints.manage']],
  ['/documents', 'Documents', Files, ['documents.view']], ['/finance', 'Invoices', Receipt, ['finance.view']], ['/pay', 'Consultant pay', Banknote, ['finance.view']], ['/payroll', 'Payroll', HandCoins, ['payroll.view']], ['/tax', 'Withholding tax', Landmark, ['finance.view']],
  ['/expenses', 'Expenses', CreditCard, ['finance.view']], ['/profit', 'Profitability', TrendingUp, ['finance.view']], ['/targets', 'Sales targets', Target, ['finance.view']],
  ['/privacy', 'Data protection', ShieldCheck, ['privacy.view']],
  ['/settings', 'Settings', Cog, ['users.manage', 'settings.manage', 'audit.view']],
]

export function App() {
  const { me, loading, error, can } = useSession()
  const { pathname } = useLocation()
  if (pathname === '/set-password') return <SetPassword />
  if (/^\/join(\/|$)/.test(pathname)) return <Suspense fallback={null}><Join /></Suspense>
  if (pathname.startsWith('/r/')) return <Navigate to={'/join/business?ref=' + encodeURIComponent(pathname.split('/')[2] ?? '')} replace />
  if (pathname.startsWith('/m/')) return <Suspense fallback={null}><MarketingLink /></Suspense>
  if (pathname.startsWith('/t/')) return <Suspense fallback={null}><TrainingLink /></Suspense>
  if (pathname.startsWith('/v/')) return <Suspense fallback={null}><VisitLink /></Suspense>
  if (pathname.startsWith('/q/')) return <Suspense fallback={null}><QuotationLink /></Suspense>
  if (pathname.startsWith('/p/')) return <Suspense fallback={null}><ProjectLink /></Suspense>
  if (loading) return <div className="grid min-h-dvh place-items-center text-soft" role="status">Loading…</div>
  if (error) return <div className="grid min-h-dvh place-items-center p-6 text-center"><div><p className="mb-4">{error.message}</p><Button onClick={() => location.reload()}>Try again</Button></div></div>
  if (!me) return <Login />
  if (me.must_set_up_two_factor) return <TwoFactorSetup />
  const home = NAV.find(n => n[3].some(can))?.[0] ?? '/account'
  const gate = (p: string[], el: React.ReactNode) => (p.some(can) ? el : <Page title="Not available">Your role does not include this area. <Link className="link" to={home}>Go to your start page</Link></Page>)
  return <Shell nav={NAV.filter(n => n[3].some(can))}><Suspense fallback={<div className="p-8 text-center text-soft" role="status">Loading…</div>}><Routes>
    <Route path="/" element={<Navigate to={home} replace />} /><Route path="/login" element={<Navigate to={home} replace />} />
    <Route path="/dashboard" element={gate(['dashboard.view'], <Dashboard />)} /><Route path="/my-work" element={gate(['projects.contribute'], <MyWork />)} />
    <Route path="/leads" element={gate(['leads.view'], <Leads />)} />
    <Route path="/businesses" element={gate(["projects.view_all"], <Businesses />)} />
    <Route path="/clients" element={gate(['clients.view'], <Clients />)} /><Route path="/clients/:id" element={gate(['clients.view'], <ClientDetail />)} />
    <Route path="/assessments" element={gate(['assessments.view'], <Assessments />)} /><Route path="/assessments/:id" element={gate(['assessments.view'], <AssessmentDetail />)} />
    <Route path="/quotations" element={gate(['quotations.view'], <Quotations />)} />
    <Route path="/engagements" element={gate(['engagements.view'], <Engagements />)} />
    <Route path="/projects" element={gate(['projects.view'], <Projects />)} /><Route path="/projects/:id" element={gate(['projects.view'], <ProjectDetail />)} />
    <Route path="/consultants" element={gate(['consultants.view'], <Consultants />)} /><Route path="/consultants/:id" element={gate(['consultants.view'], <ConsultantDetail />)} />
    <Route path="/documents" element={gate(['documents.view'], <Documents />)} /><Route path="/finance" element={gate(['finance.view'], <Finance />)} />
    <Route path="/pay" element={gate(['finance.view'], <Pay />)} /><Route path="/my-pay" element={gate(['pay.own'], <MyPay />)} /><Route path="/tax" element={gate(['finance.view'], <Tax />)} />
    <Route path="/payroll" element={gate(['payroll.view'], <Payroll />)} />
    <Route path="/expenses" element={gate(['finance.view'], <Expenses />)} /><Route path="/profit" element={gate(['finance.view'], <Profit />)} />
    <Route path="/targets" element={gate(['finance.view'], <Targets />)} />
    <Route path="/visits" element={gate(['visits.view'], <Visits />)} /><Route path="/visits/:id" element={gate(['visits.view'], <VisitDetail />)} />
    <Route path="/training" element={gate(['training.view'], <Training />)} /><Route path="/training/courses/:id" element={gate(['training.view'], <CourseDetail />)} /><Route path="/training/:id" element={gate(['training.view'], <TrainingDetail />)} />
    <Route path="/my-learning" element={gate(['training.deliver'], <MyLearning />)} /><Route path="/my-learning/:id" element={gate(['training.deliver'], <MyLearning />)} />
    <Route path="/retention" element={gate(['loyalty.view'], <Retention />)} />
    <Route path="/reports" element={gate(['reports.view'], <Reports />)} /><Route path="/placements" element={gate(['projects.manage'], <Placements />)} />
    <Route path="/marketing" element={gate(['marketing.view'], <Marketing />)} /><Route path="/marketing/:id" element={gate(['marketing.view'], <MarketingDetail />)} />
    <Route path="/quality" element={gate(['complaints.manage'], <Quality />)} />
    <Route path="/privacy" element={gate(['privacy.view'], <Privacy />)} />
    <Route path="/settings" element={gate(['users.manage', 'settings.manage', 'audit.view'], <Settings />)} />
    <Route path="/notifications" element={gate(['projects.view_all', 'leads.view', 'consultants.view', 'visits.view', 'marketing.view', 'reports.view'], <Alerts />)} />
    <Route path="/account" element={<TwoFactorSetup inside />} />
    <Route path="*" element={<Page title="Page not found"><Link className="link" to={home}>Go to your start page</Link></Page>} />
  </Routes></Suspense></Shell>
}