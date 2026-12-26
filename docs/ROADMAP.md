# Roadmap

What has been built against [REQUIREMENTS.md](REQUIREMENTS.md), section by section, and what comes next. Last updated 26 December 2026.

"Phase" is the phase in section 33 of the requirements.

## Section by section

| Section | Phase | State | What is still missing |
|---|---|---|---|
| 2 National business mapping | 1 | Built | A visual map. Counties are shown as a table. Existing records must be imported or typed in |
| 3 Business tiers | 1 | Built | Management must confirm the tier names and starting scores |
| 4 Business profile and journey | 1 | Partly | Recruitment history |
| 5 Consultant sourcing | 1 | Built | Nothing known. Retainers and commissions are set for each consultant |
| 6 Consultant training portal | 4 | Built | The company's own procedures, videos and assessments must be added as courses |
| 7 Technical training modules | 4 | Built | The content for the 19 subjects. Before-and-after photos are added on the visit, not on the class |
| 8 Business owner consultancy and coaching | 2 | Built | Tracking whether each recommendation was carried out, beyond the action plan |
| 9, 10 Staff, manager and receptionist training | 4 | Built | Live online lessons. An online class holds a link to your meeting tool |
| 11 Ongoing management support | 2 | Built | A checklist of the activities expected at each visit |
| 12 Digital marketing management | 4 | Built | Results are typed in and content is published by hand. Direct connections to the platforms need business accounts and approval from each platform |
| 13 New business setup projects | 2 | Built | The owner uses a private link, not an account with a password |
| 14 Saturday planning | 2 | Built | The planned fee is worked out from the consultant's agreement |
| 15 Attendance and location check-in | 2 | Built | A browser location can be faked, so treat it as supporting evidence. It needs an internet connection |
| 16 Service delivery and verification | 2 | Built | Video files. Reports accept photos and documents |
| 17 Consultant performance | 2, 3 | Built | Visits, hours, ratings, earnings, tax and payments. Formal reviews are under section 29 |
| 18 Finance and commissions | 3 | Partly | Commission agreements, earnings, approved payments, statements, expenses, staff payroll and payslips work. Quotations work, with approval and part invoices. Automatic M-Pesa or bank payments do not exist |
| 19 Consultant tax compliance | 3 | Built | Withholding tax, deadlines, payments to KRA and certificates are recorded by hand. Nothing is sent to iTax or eTIMS, and deadlines do not allow for public holidays |
| 20 Profitability | 3 | Built | By client, project, service, county, tier and consultant. Staff time is not shared out between clients |
| 21 Market intelligence | 5 | Partly | Coverage by county and tier |
| 22 Leads and sales | 1 | Partly | Automatic import from social media and recorded calls do not exist. Quotations serve as proposals; there is no designed proposal document |
| 23 Loyalty and referrals | 4 | Built | Withholding tax on rewards to outside referrers. Referrers have a link but no page of their own to follow their rewards. Automatic service discounts on invoices |
| 24 Bulk SMS, email and WhatsApp | 4 | Not built | Marketing consent is recorded, ready for use |
| 25 Website and social links | 1 | Partly | Business registration and consultant application are public. Bookings, professional registration, training applications, payments and referrals are not |
| 26 User roles | 1 | Partly | Owners, business managers and industry professionals cannot sign in. |
| 27 CEO dashboard | 5 | Partly | Measures that depend on the areas above |
| 28 Automated reports | 5 | Built | 16 reports with filters, PDF and Excel. Last week's report is announced every Monday |
| 29 Quality assurance | 2 | Built | Formal performance reviews. Repeated low ratings and high performers are flagged |
| 30 Security and data protection | All | Built | Automatic backups must be set up on the chosen server |
| 31 Mobile and offline use | 5 | Partly | Works on phones. Cannot be installed to the home screen or used offline |

## Order of work

1. **Phase 1, business and consultant database.** Mapping, tiers, public forms and consultant details are built. The gaps are listed above.
2. **Phase 2, operations.** Weekly plan, client confirmation, attendance, the ten-step chain, support packages, ratings and complaints are built. So are new business setup projects (section 13), with stages, budgets, payments and the owner's page.
3. **Phase 3, finance.** Commission agreements, consultant earnings, withholding tax, payments, statements, expenses, profitability, staff payroll and quotations are built. Automatic M-Pesa and bank payments are not.
4. **Phase 4, training, marketing and retention.** Training (sections 6, 7, 9 and 10) and client retention (section 23) are built. Digital marketing (section 12) is built. Bulk messages (section 24) are not.
5. **Phase 5, reports, national expansion and offline use.**

## Decisions and accounts needed from the company

| Needed for | What |
|---|---|
| Opening the public forms | Approved privacy notices, published in the system |
| Going live | Server and domain address, email (SMTP) account |
| Phase 2 | Confirm or change the starting rules: 150 metres counts as at the site, late means 15 minutes, reports are due 24 hours after a visit, and complaints must be resolved in 1, 3 or 7 days by severity. Decide what happens when a client never answers; staff can record an answer by phone, but nothing is approved automatically |
| Phase 3 | The real commission rates, and whether each is payable when the work is validated or when the client has paid. An accountant's confirmation of three things: the withholding tax rates, whether the KES 24,000 monthly exemption applies to consultancy fees, and the deadline (KRA's page on withholding tax says 5 working days after deduction, but one of its older answers says the 20th of the next month). Nobody can be paid until finance confirms a rate in the system |
| Payroll | An accountant's confirmation of every figure under *Payroll*, *Rates*, and of four points: NSSF is taken off before PAYE inside the KES 30,000 pension limit (KRA's brochure does not name NSSF); Housing Levy is also charged on commission and bonus; the NITA levy is KES 50 for each employee; a part month is paid by calendar days. NSSF limits from February 2027 must be added when they are announced |
| Training | The written standard, exam and trainer's guide for each subject, which courses every consultant must hold, and how long certificates last |
| Client retention | The referral percentage and when it is paid (now 5% of the first agreement, once the client has paid it all), what a point is worth, the benefits, and after how many days a client counts as quiet (now 90). An accountant's view on tax for rewards to outside referrers |
| Setup projects | The usual stages, their length and order. The ready-made plan uses the document's lengths where it gives them and estimates for the rest |
| Quotations | Standard terms, the deposit you ask for, and a lawyer's view on whether a typed name on the private link is enough proof of acceptance |
| M-Pesa | A paybill or till with Daraja access |
| SMS and WhatsApp | A provider account, registered sender name, and approved WhatsApp templates |
| Social media enquiries | Business accounts and each platform's approval |
| KRA | A decision on which steps stay manual in iTax and eTIMS |
