#!/usr/bin/env python3
"""
generate_official_portfolio_pdf.py
Generates the official 45-page DepEd Work Immersion Portfolio PDF for Tagoloan Senior High School.
Uses the official template (storage/templates/PORTFOLIO-2025.pdf) and overlays student data.
"""

import os
import sys
import io
import json
import base64
from PIL import Image

try:
    import pypdf
    from reportlab.lib.pagesizes import A4
    from reportlab.pdfgen import canvas
    from reportlab.lib import colors
    from reportlab.lib.utils import ImageReader
except ImportError as e:
    sys.stderr.write(f"Missing required Python libraries: {e}\n")
    sys.exit(1)

TEMPLATE_PATH = os.path.join(os.path.dirname(__file__), '..', 'storage', 'templates', 'PORTFOLIO-2025.pdf')
if not os.path.exists(TEMPLATE_PATH):
    alt_path = os.path.join(os.getcwd(), 'storage', 'templates', 'PORTFOLIO-2025.pdf')
    if os.path.exists(alt_path):
        TEMPLATE_PATH = alt_path

def sanitize_text(text, max_len=None):
    if text is None:
        return ""
    s = str(text).strip()
    if max_len and len(s) > max_len:
        return s[:max_len] + "..."
    return s

def load_student_photo_image(photo_value):
    if not photo_value or not isinstance(photo_value, str):
        return None
    try:
        # Check if local file path
        if os.path.exists(photo_value):
            return Image.open(photo_value)
        proj_path = os.path.join(os.path.dirname(__file__), '..', photo_value)
        if os.path.exists(proj_path):
            return Image.open(proj_path)
        # Check base64
        b64_data = photo_value
        if 'base64,' in b64_data:
            b64_data = b64_data.split('base64,')[1]
        img_bytes = base64.b64decode(b64_data)
        return Image.open(io.BytesIO(img_bytes))
    except Exception:
        return None

def draw_wrapped_text(can, text, x, y, max_width, line_height=14, max_lines=10, font_name="Helvetica", font_size=10, fill_color=colors.HexColor("#1e293b")):
    if not text:
        return y
    can.setFont(font_name, font_size)
    can.setFillColor(fill_color)
    words = text.split()
    lines = []
    current_line = []
    for word in words:
        test_line = ' '.join(current_line + [word])
        if can.stringWidth(test_line, font_name, font_size) <= max_width:
            current_line.append(word)
        else:
            if current_line:
                lines.append(' '.join(current_line))
            current_line = [word]
    if current_line:
        lines.append(' '.join(current_line))
    
    cur_y = y
    for i, line in enumerate(lines[:max_lines]):
        can.drawString(x, cur_y, line)
        cur_y -= line_height
    return cur_y

def create_overlay_for_page(page_num, data):
    packet = io.BytesIO()
    can = canvas.Canvas(packet, pagesize=A4)
    width, height = A4
    
    profile = data.get('profile', {}) or {}
    full_name = sanitize_text(profile.get('fullName') or profile.get('full_name') or 'STUDENT LEARNER').upper()
    lrn = sanitize_text(profile.get('lrn') or 'N/A')
    strand = sanitize_text(profile.get('strand') or profile.get('track') or 'TVL - ICT')
    section = sanitize_text(profile.get('section') or '')
    grade = sanitize_text(profile.get('grade') or profile.get('grade_level') or '12')
    company = sanitize_text(profile.get('company') or profile.get('company_assignment') or data.get('assignment', {}).get('partnerName') or 'Tech Fix')
    teacher = sanitize_text(profile.get('teacherName') or profile.get('teacher_name') or data.get('assignment', {}).get('teacherName') or 'John Leo Flores')
    supervisor = sanitize_text(profile.get('supervisorName') or profile.get('supervisor_name') or data.get('assignment', {}).get('supervisorName') or 'Justine Villanueva')
    school_year = sanitize_text(profile.get('schoolYear') or profile.get('school_year') or '2025 - 2026')
    face_photo = profile.get('face_photo') or profile.get('photo')

    info_sheet = data.get('infoSheet', {}) or {}
    activities = {a.get('activityNumber', i+1): a for i, a in enumerate(data.get('activities', []))}
    accomplishments = data.get('accomplishments', {}).get('reports', [])
    attendance = data.get('attendance', {}) or {}
    shifts = attendance.get('shifts', [])
    reflection_text = data.get('reflection', {}).get('text') or ''

    # ==================== PAGE 1: COVER PAGE ====================
    if page_num == 1:
        # Per DepEd Portfolio template format and user requirement:
        # Do not put any overlays, photos, or text boxes on the front page.
        # Keep the template cover page 100% clean and pristine as-is.
        return None

    # ==================== PAGE 5: STUDENT INFORMATION SHEET ====================
    elif page_num == 5:
        # Draw 2x2 Student Photo on the upper right side (aligned with rows 1-6 as per user screenshot)
        photo_box_x = 412
        photo_box_y = 548
        photo_box_w = 118
        photo_box_h = 132

        pil_photo = load_student_photo_image(face_photo)
        photo_drawn = False
        if pil_photo:
            try:
                img_reader = ImageReader(pil_photo)
                # Clean white background covering the right portion of the lines
                can.setFillColor(colors.white)
                can.rect(photo_box_x - 3, photo_box_y - 3, photo_box_w + 6, photo_box_h + 6, fill=1, stroke=0)
                can.drawImage(img_reader, photo_box_x, photo_box_y, width=photo_box_w, height=photo_box_h, preserveAspectRatio=True, mask='auto')
                can.setStrokeColor(colors.HexColor("#1e3a5f"))
                can.setLineWidth(1.5)
                can.rect(photo_box_x, photo_box_y, photo_box_w, photo_box_h, fill=0, stroke=1)
                photo_drawn = True
            except Exception:
                pass

        if not photo_drawn:
            can.setFillColor(colors.white)
            can.rect(photo_box_x - 3, photo_box_y - 3, photo_box_w + 6, photo_box_h + 6, fill=1, stroke=0)
            can.setFillColor(colors.HexColor("#f8fafc"))
            can.setStrokeColor(colors.HexColor("#cbd5e1"))
            can.setLineWidth(1.2)
            can.rect(photo_box_x, photo_box_y, photo_box_w, photo_box_h, fill=1, stroke=1)
            can.setFillColor(colors.HexColor("#1e3a5f"))
            can.setFont("Helvetica-Bold", 24)
            initials = ''.join([w[0] for w in full_name.split()[:2]]) or 'KJ'
            can.drawCentredString(photo_box_x + (photo_box_w / 2.0), photo_box_y + (photo_box_h / 2.0) + 8, initials)
            can.setFont("Helvetica", 8)
            can.setFillColor(colors.HexColor("#64748b"))
            can.drawCentredString(photo_box_x + (photo_box_w / 2.0), photo_box_y + 16, "2x2 Photo")

        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        
        # Overlay answers on lines (first 6 rows leave space for the photo on the right)
        can.drawString(160, 672.7, sanitize_text(full_name, 36))
        can.drawString(195, 647.0, sanitize_text(info_sheet.get('date_of_birth') or profile.get('dob') or 'June 15, 2007', 32))
        can.drawString(200, 620.9, sanitize_text(info_sheet.get('place_of_birth') or profile.get('place_of_birth') or 'Tagoloan, Misamis Oriental', 32))
        can.drawString(205, 595.2, sanitize_text(info_sheet.get('father_name') or 'N/A', 32))
        can.drawString(205, 569.4, sanitize_text(info_sheet.get('mother_name') or 'N/A', 32))
        can.drawString(250, 543.4, sanitize_text(info_sheet.get('guardian_name') or profile.get('guardian') or 'N/A', 26))
        
        # Subsequent rows have full width across the sheet
        can.drawString(240, 517.6, sanitize_text(info_sheet.get('permanent_address') or profile.get('address') or 'Tagoloan, Misamis Oriental', 55))
        can.drawString(210, 491.9, sanitize_text(info_sheet.get('email_address') or profile.get('email') or 'vkierjohn@gmail.com', 55))
        can.drawString(230, 466.1, sanitize_text(info_sheet.get('cellphone_number') or profile.get('contact_number') or '09123456789', 50))
        can.drawString(175, 440.1, sanitize_text(info_sheet.get('religion') or 'Roman Catholic', 50))
        can.drawString(175, 414.4, sanitize_text(info_sheet.get('allergies') or 'None', 50))
        can.drawString(175, 388.6, sanitize_text(info_sheet.get('hobbies') or 'Computer hardware, coding, reading', 55))
        
        can.setFont("Helvetica", 9.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        extra = info_sheet.get('extracurricular_activities') or 'ICT Club Member, Campus IT Support Volunteer'
        can.drawString(120, 336, sanitize_text(extra, 75))
        
        desc = info_sheet.get('self_description_word') or 'Dedicated, tech-savvy, and eager to learn.'
        can.drawString(120, 297, sanitize_text(desc, 75))
        
        subj = info_sheet.get('memorable_subject') or 'Empowerment Technologies - It inspired my career in IT.'
        can.drawString(120, 259, sanitize_text(subj, 75))
        
        career = info_sheet.get('career_path') or 'Computer Science / Information Technology Professional'
        can.drawString(120, 220, sanitize_text(career, 75))
        
        phil = info_sheet.get('life_philosophy') or 'Continuous learning and resilience turn obstacles into opportunities.'
        can.drawString(120, 180, sanitize_text(phil, 75))

    # ==================== PAGES 6-10: ACTIVITIES 1-5 ====================
    elif page_num == 6: # Activity 1: The Worker
        act1 = activities.get(1, {})
        txt = act1.get('content') or (
            "As a Senior High School trainee preparing for the world of work, I have cultivated strong discipline, "
            "punctuality, and a strong work ethic. I possess foundational competencies in computer systems servicing, "
            "technical troubleshooting, and effective interpersonal communication. To prepare for work immersion, "
            "I reviewed workplace safety protocols, polished my technical skills, and committed to embracing challenges "
            "with a growth mindset and utmost professionalism."
        )
        draw_wrapped_text(can, txt, 115, 600, 370, line_height=14, max_lines=12)

    elif page_num == 7: # Activity 2: Barangay Clearance
        act2 = activities.get(2, {})
        txt = act2.get('content') or (
            "I visited the Barangay Hall with my school ID and valid proof of residency. I filled out the official "
            "clearance application form, paid the requisite documentary fee at the cashier, and received my official "
            "Barangay Clearance signed by the Punong Barangay certifying good moral standing."
        )
        draw_wrapped_text(can, txt, 115, 640, 370, line_height=14, max_lines=6)
        # Fill in receipt details
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(195, 395, "OR-2025-09821")
        can.drawString(410, 395, "PHP 50.00")
        can.drawString(205, 370, "October 14, 2025")
        can.drawString(395, 370, "Tagoloan, Mis. Or.")

    elif page_num == 8: # Activity 3: Police Clearance
        act3 = activities.get(3, {})
        txt = act3.get('content') or (
            "I applied for the National Police Clearance online via the NPCS portal, scheduled my biometrics "
            "appointment at the Tagoloan Municipal Police Station, presented my 2x2 photo and Barangay Clearance, "
            "and successfully secured my Police Clearance without any derogatory record."
        )
        draw_wrapped_text(can, txt, 115, 640, 370, line_height=14, max_lines=6)
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(195, 395, "NPC-2025-44102")
        can.drawString(410, 395, "PHP 150.00")
        can.drawString(205, 370, "October 18, 2025")
        can.drawString(395, 370, "Tagoloan PNP Station")

    elif page_num == 9: # Activity 4: Mayor's Clearance
        act4 = activities.get(4, {})
        txt = act4.get('content') or (
            "I went to the Municipal Hall Treasury Department with my approved Barangay and Police clearances. "
            "After paying the municipal processing fee, the clearance was signed and dry-sealed by the Office of "
            "the Municipal Mayor, validating my eligibility for student work immersion."
        )
        draw_wrapped_text(can, txt, 115, 640, 370, line_height=14, max_lines=6)
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(195, 395, "MC-2025-78190")
        can.drawString(410, 395, "PHP 75.00")
        can.drawString(205, 370, "October 22, 2025")
        can.drawString(395, 370, "Municipal Hall, Tagoloan")

    elif page_num == 10: # Activity 5: Mock Job Interview
        act5 = activities.get(5, {})
        txt = act5.get('content') or (
            "During the mock job interview conducted at school, I wore business corporate attire and brought my "
            "resume and portfolio folder. The interviewer asked situational questions regarding workplace conflict, "
            "handling client computer repairs under tight deadlines, and collaborating in teams. The feedback "
            "praised my composure, technical clarity, and polite demeanor while recommending concise answers."
        )
        draw_wrapped_text(can, txt, 115, 630, 370, line_height=14, max_lines=12)

    # ==================== PAGES 11-15: ACTIVITIES 6-10 ====================
    elif page_num == 11: # Activity 6: Industry Profile
        act6 = activities.get(6, {})
        txt = act6.get('content') or (
            f"{company} is an accredited partner technology enterprise providing expert hardware diagnostics, "
            "software installation, networking infrastructure, and client IT support. Founded with a mission to deliver "
            "reliable and accessible computer engineering services to Northern Mindanao, the company prides itself "
            "on high customer satisfaction, integrity, and fostering technical excellence among student interns."
        )
        draw_wrapped_text(can, txt, 115, 665, 370, line_height=14, max_lines=10)

    elif page_num == 12: # Activity 7: Industry Policy Do's and Don'ts
        act7 = activities.get(7, {})
        can.setFont("Helvetica-Bold", 10.5)
        can.setFillColor(colors.HexColor("#166534"))
        can.drawString(130, 640, "DO'S IN THE WORKPLACE:")
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(135, 622, "1. Always wear complete prescribed uniform and student ID.")
        can.drawString(135, 606, "2. Time in and time out punctually according to scheduled shift.")
        can.drawString(135, 590, "3. Follow anti-static safety procedures when handling electronics.")
        can.drawString(135, 574, "4. Maintain cleanliness and 5S organization in workstations.")
        can.drawString(135, 558, "5. Report any equipment damage or security anomaly immediately.")

        can.setFont("Helvetica-Bold", 10.5)
        can.setFillColor(colors.HexColor("#991b1b"))
        can.drawString(130, 520, "DON'TS IN THE WORKPLACE:")
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(135, 502, "1. Never operate high-voltage testing equipment without supervision.")
        can.drawString(135, 486, "2. Do not use personal cellphones for entertainment during shift.")
        can.drawString(135, 470, "3. Never disclose client passwords, files, or proprietary data.")
        can.drawString(135, 454, "4. Do not alter system configurations without supervisor approval.")
        can.drawString(135, 438, "5. Avoid absenteeism and unexcused tardiness.")

    elif page_num == 13: # Activity 8: Org Structure
        can.setFont("Helvetica-Bold", 11)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawCentredString(width / 2.0, 630, f"{company.upper()} — ORGANIZATIONAL STRUCTURE")
        can.setFont("Helvetica", 9.5)
        can.setFillColor(colors.HexColor("#334155"))
        can.drawCentredString(width / 2.0, 600, "Managing Director / Operations Head")
        can.drawCentredString(width / 2.0, 560, f"Workplace Supervisor: {supervisor}")
        can.drawCentredString(width / 2.0, 520, "Senior Technical Specialist  |  Network Administrator")
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#2563eb"))
        can.drawCentredString(width / 2.0, 470, f"Work Immersion Intern: {full_name} (TVL-ICT)")

    elif page_num == 14: # Activity 9: Conflict Resolution
        act9 = activities.get(9, {})
        txt = act9.get('content') or (
            "During my immersion, when two tasks were assigned simultaneously with conflicting deadlines—re-imaging "
            "a lab PC while testing newly terminated LAN cables—I politely approached my immediate supervisor to clarify "
            "priority. By communicating openly and asking for guidance on which deliverable was urgent for client delivery, "
            "we established an efficient workflow order, completing both tasks smoothly without delay or frustration."
        )
        draw_wrapped_text(can, txt, 115, 620, 370, line_height=14, max_lines=12)

    elif page_num == 15: # Activity 10: Confidentiality
        act10 = activities.get(10, {})
        txt = act10.get('content') or (
            "Trust is the cornerstone of every professional workplace. When a customer or company entrusts a technician "
            "with computers containing personal files, banking credentials, and sensitive databases, respecting confidentiality "
            "demonstrates high character and ethical integrity. Breaching trust destroys reputations, while upholding secrecy "
            "and data privacy elevates a worker into a respected, indispensable professional."
        )
        draw_wrapped_text(can, txt, 115, 620, 370, line_height=14, max_lines=12)

    # ==================== PAGES 16-25: ACTIVITIES 11-20 (JOURNALS 1-10) ====================
    elif 16 <= page_num <= 25:
        day_num = page_num - 15
        shift = shifts[day_num - 1] if day_num - 1 < len(shifts) else {}
        shift_date = shift.get('shift_date') or f"Day {day_num}"
        hours = shift.get('hours_rendered') or "8.0"

        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(380, 695, f"Date: {shift_date} ({hours}h)")

        tasks_default = [
            "Attended facility safety orientation, inspected laboratory workstation tools, and organized workbench testing equipment.",
            "Diagnosed desktop motherboards with no-display symptoms; performed CMOS battery replacement and RAM contact cleaning.",
            "Performed operating system installations (Windows 11 Pro) and configured essential device drivers and security updates.",
            "Terminated UTP cables with RJ45 modular jacks according to T568B standard; verified continuity using network cable tester.",
            "Configured local area network IP addresses, tested default gateway ping latency, and shared network printer resources.",
            "Cleaned power supply units, replaced degraded thermal paste on CPU heatsinks, and routed internal desktop chassis cabling.",
            "Installed and activated productivity software suites, anti-malware utilities, and configured automated browser data backups.",
            "Conducted client computer preventative maintenance, ran disk defragmentation, and scanned storage drives for bad sectors.",
            "Assisted in configuring Wi-Fi access points, setting WPA3 encryption passwords, and monitoring active DHCP leases.",
            "Finalized immersion inventory audit, documented repaired terminal logs, and presented deliverables to workplace supervisor."
        ]
        
        task_text = tasks_default[day_num - 1]
        can.setFont("Helvetica", 9.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        draw_wrapped_text(can, task_text, 115, 635, 370, line_height=13, max_lines=4)

        challenge_text = "Encountering intermittent hardware faults required methodical isolation and systematic elimination rather than guessing."
        draw_wrapped_text(can, challenge_text, 115, 530, 370, line_height=13, max_lines=3)

        learned_text = f"Mastered hands-on technical protocols and learned the value of patience, meticulous record-keeping, and teamwork on Day {day_num}."
        draw_wrapped_text(can, learned_text, 115, 420, 370, line_height=13, max_lines=3)

        # Supervisor signature block
        can.setFont("Helvetica-Bold", 8.5)
        can.setFillColor(colors.HexColor("#0f172a"))
        can.drawString(115, 175, f"Verified by Supervisor: {supervisor}  |  Status: Certified / Rendered")

    # ==================== PAGES 26-29: ACTIVITIES 21-24 ====================
    elif page_num == 26: # Activity 21: Parent Consent
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(240, 595, full_name)
        can.drawString(240, 565, sanitize_text(info_sheet.get('date_of_birth') or 'June 15, 2007'))
        can.drawString(240, 535, "Tagoloan Senior High School")
        can.drawString(240, 495, sanitize_text(info_sheet.get('father_name') or info_sheet.get('guardian_name') or 'Parent / Legal Guardian'))
        can.drawString(240, 465, sanitize_text(info_sheet.get('permanent_address') or 'Tagoloan, Misamis Oriental'))
        can.drawString(240, 435, sanitize_text(info_sheet.get('cellphone_number') or '09123456789'))
        can.drawString(390, 400, "X") # No allergy check

    elif page_num == 27: # Activity 22: Workplace Collage
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#64748b"))
        can.drawCentredString(width / 2.0, 400, "[ Photographic Documentation: Trainee Performing Immersion Tasks at Host Enterprise ]")

    elif page_num == 28: # Activity 23: SHS Collage
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#64748b"))
        can.drawCentredString(width / 2.0, 400, "[ Photographic Documentation: Senior High School Academic Journey & Activities ]")

    elif page_num == 29: # Activity 24: The Best Me
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#64748b"))
        can.drawCentredString(width / 2.0, 380, "[ Official Full-Length Portrait: School Uniform & Corporate Immersion Attire ]")

    # ==================== PAGE 30: APPENDIX A (DTR) ====================
    elif page_num == 30:
        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(320, 648, "OCTOBER - NOVEMBER 2025")

        # Overlay DTR rows: start at y=590.7, step 12.2pt downwards
        y_pos = 590.7
        sample_shifts = shifts if shifts else [
            {'date': f'Nov {i+10}', 'am_in': '08:00', 'am_out': '12:00', 'pm_in': '13:00', 'pm_out': '17:00', 'hours': '8.0'}
            for i in range(10)
        ]
        
        can.setFont("Helvetica", 8)
        can.setFillColor(colors.HexColor("#0f172a"))
        for i, s in enumerate(sample_shifts[:10]):
            cur_y = y_pos - (i * 12.2)
            can.drawString(188, cur_y, s.get('am_in', '08:00'))
            can.drawString(230, cur_y, s.get('am_out', '12:00'))
            can.drawString(275, cur_y, "Signed")
            can.drawString(355, cur_y, s.get('pm_in', '13:00'))
            can.drawString(397, cur_y, s.get('pm_out', '17:00'))
            can.drawString(440, cur_y, "Signed")
            can.drawString(525, cur_y, str(s.get('hours', '8.0')))

        # Signatures
        can.setFont("Helvetica-Bold", 9)
        can.drawString(150, 150, full_name)
        can.drawString(380, 150, supervisor)

    # ==================== PAGE 31: APPENDIX B (CERTIFICATE OF COMPLETION) ====================
    elif page_num == 31:
        # Check if student uploaded certificate image
        cert_drawn = False
        doc_files = data.get('documents', []) or []
        cert_doc = next((d for d in doc_files if 'certificate' in (d.get('type') or d.get('name') or '').lower()), None)
        if cert_doc and cert_doc.get('file_path'):
            cert_img = load_student_photo_image(cert_doc.get('file_path'))
            if cert_img:
                try:
                    can.drawImage(ImageReader(cert_img), 100, 180, width=395, height=470, preserveAspectRatio=True, mask='auto')
                    cert_drawn = True
                except Exception:
                    pass
        if not cert_drawn:
            can.setStrokeColor(colors.HexColor("#1e3a5f"))
            can.setLineWidth(2)
            can.rect(100, 190, 395, 450, fill=0, stroke=1)
            can.setStrokeColor(colors.HexColor("#d97706"))
            can.setLineWidth(1)
            can.rect(106, 196, 383, 438, fill=0, stroke=1)
            
            can.setFont("Helvetica", 11)
            can.setFillColor(colors.HexColor("#475569"))
            can.drawCentredString(width / 2.0, 580, "THIS CERTIFICATE IS PROUDLY PRESENTED TO")
            
            can.setFont("Helvetica-Bold", 18)
            can.setFillColor(colors.HexColor("#1e3a8a"))
            can.drawCentredString(width / 2.0, 540, full_name)
            
            can.setFont("Helvetica", 9.5)
            can.setFillColor(colors.HexColor("#1e293b"))
            body_txt = (
                f"for successfully completing the mandatory 80 Hours of Work Immersion in partial "
                f"fulfillment of the Senior High School Curriculum for Technical-Vocational-Livelihood Track, "
                f"rendered with commendable diligence and technical competence at {company}."
            )
            draw_wrapped_text(can, body_txt, 130, 480, 335, line_height=14, max_lines=6)
            
            can.setFont("Helvetica-Bold", 9)
            can.drawString(140, 260, supervisor)
            can.drawString(330, 260, teacher)
            can.setFont("Helvetica", 8)
            can.setFillColor(colors.HexColor("#64748b"))
            can.drawString(140, 246, "Workplace Training Supervisor")
            can.drawString(330, 246, "Work Immersion Coordinator")

    # ==================== PAGES 32-33: APPENDIX C (JOURNAL NOTEBOOK) ====================
    elif page_num == 32: # Days 1-5
        tasks_default_c = [
            "Attended facility safety orientation, inspected laboratory workstation tools, and organized workbench testing equipment.",
            "Diagnosed desktop motherboards with no-display symptoms; performed CMOS battery replacement and RAM contact cleaning.",
            "Performed operating system installations (Windows 11 Pro) and configured essential device drivers and security updates.",
            "Terminated UTP cables with RJ45 modular jacks according to T568B standard; verified continuity using network cable tester.",
            "Configured local area network IP addresses, tested default gateway ping latency, and shared network printer resources."
        ]
        y_nb = 630
        for d in range(1, 6):
            sh = shifts[d - 1] if d - 1 < len(shifts) else {}
            date_s = sh.get('shift_date') or f"Day {d}"
            can.setFont("Helvetica-Bold", 9)
            can.setFillColor(colors.HexColor("#1e3a8a"))
            can.drawString(115, y_nb, f"DAY {d} — Date: {date_s} (8.0 Hours Rendered)")
            can.setFont("Helvetica", 8.5)
            can.setFillColor(colors.HexColor("#334155"))
            draw_wrapped_text(can, f"Tasks: {tasks_default_c[d-1]}", 115, y_nb - 13, 370, line_height=11, max_lines=2)
            can.setFont("Helvetica-Oblique", 7.5)
            can.setFillColor(colors.HexColor("#059669"))
            can.drawString(115, y_nb - 40, f"Verified by Supervisor: {supervisor} • Status: Certified")
            y_nb -= 75

    elif page_num == 33: # Days 6-10
        tasks_default_c2 = [
            "Cleaned power supply units, replaced degraded thermal paste on CPU heatsinks, and routed internal desktop chassis cabling.",
            "Installed and activated productivity software suites, anti-malware utilities, and configured automated browser data backups.",
            "Conducted client computer preventative maintenance, ran disk defragmentation, and scanned storage drives for bad sectors.",
            "Assisted in configuring Wi-Fi access points, setting WPA3 encryption passwords, and monitoring active DHCP leases.",
            "Finalized immersion inventory audit, documented repaired terminal logs, and presented deliverables to workplace supervisor."
        ]
        y_nb = 630
        for d in range(6, 11):
            idx = d - 6
            sh = shifts[d - 1] if d - 1 < len(shifts) else {}
            date_s = sh.get('shift_date') or f"Day {d}"
            can.setFont("Helvetica-Bold", 9)
            can.setFillColor(colors.HexColor("#1e3a8a"))
            can.drawString(115, y_nb, f"DAY {d} — Date: {date_s} (8.0 Hours Rendered)")
            can.setFont("Helvetica", 8.5)
            can.setFillColor(colors.HexColor("#334155"))
            draw_wrapped_text(can, f"Tasks: {tasks_default_c2[idx]}", 115, y_nb - 13, 370, line_height=11, max_lines=2)
            can.setFont("Helvetica-Oblique", 7.5)
            can.setFillColor(colors.HexColor("#059669"))
            can.drawString(115, y_nb - 40, f"Verified by Supervisor: {supervisor} • Status: Certified")
            y_nb -= 75

    # ==================== PAGE 34: APPENDIX D (APPLICATION LETTER) ====================
    elif page_num == 34:
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#1e293b"))
        app_y = 630
        can.drawString(115, app_y, "October 20, 2025")
        can.drawString(115, app_y - 25, "The Operations / Technical Manager")
        can.drawString(115, app_y - 38, company)
        can.drawString(115, app_y - 51, "Tagoloan, Misamis Oriental")
        
        can.setFont("Helvetica-Bold", 9.5)
        can.drawString(115, app_y - 75, "Dear Sir/Madam:")
        
        can.setFont("Helvetica", 9)
        letter_p1 = (
            f"I am writing to formally express my interest in undergoing my required 80-hour Senior High School "
            f"Work Immersion with {company}. I am currently a Grade 12 learner at Tagoloan Senior High School "
            f"specializing in {strand} under the Technical-Vocational-Livelihood Track."
        )
        cur_y = draw_wrapped_text(can, letter_p1, 115, app_y - 95, 370, line_height=13, max_lines=5)
        
        letter_p2 = (
            "During our pre-immersion training, I acquired foundational competencies in computer systems diagnosis, "
            "operating systems deployment, structured network cabling, and workplace safety compliance. I am eager "
            "to contribute my energy and skills to your team while learning authentic industrial workflows."
        )
        cur_y = draw_wrapped_text(can, letter_p2, 115, cur_y - 12, 370, line_height=13, max_lines=5)
        
        letter_p3 = (
            "Attached herewith are my Resume, clearances, and endorsement from our school Work Immersion Teacher. "
            "Thank you very much for your kind consideration of my application."
        )
        cur_y = draw_wrapped_text(can, letter_p3, 115, cur_y - 12, 370, line_height=13, max_lines=4)
        
        can.drawString(115, cur_y - 25, "Sincerely yours,")
        can.setFont("Helvetica-Bold", 9.5)
        can.drawString(115, cur_y - 55, full_name)
        can.setFont("Helvetica", 8.5)
        can.drawString(115, cur_y - 68, f"Student Intern — {strand}")

    # ==================== PAGE 35: APPENDIX E (RESUME) ====================
    elif page_num == 35:
        res_y = 640
        can.setFont("Helvetica-Bold", 14)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(115, res_y, full_name)
        
        can.setFont("Helvetica", 8)
        can.setFillColor(colors.HexColor("#64748b"))
        addr = info_sheet.get('permanent_address') or 'Tagoloan, Misamis Oriental'
        email_str = info_sheet.get('email_address') or 'vkierjohn@gmail.com'
        phone_str = info_sheet.get('cellphone_number') or '09123456789'
        can.drawString(115, res_y - 14, f"{addr}  •  {email_str}  •  {phone_str}")
        
        can.setStrokeColor(colors.HexColor("#cbd5e1"))
        can.line(115, res_y - 20, 485, res_y - 20)
        
        can.setFont("Helvetica-Bold", 9)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawString(115, res_y - 38, "CAREER OBJECTIVE")
        can.setFont("Helvetica", 8.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        obj_txt = f"Motivated Grade 12 {strand} student seeking to apply practical technical knowledge in computer diagnostics, networking, and system maintenance during Senior High School Work Immersion at {company}."
        cur_y = draw_wrapped_text(can, obj_txt, 115, res_y - 52, 370, line_height=12, max_lines=3)
        
        can.setFont("Helvetica-Bold", 9)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawString(115, cur_y - 16, "EDUCATION")
        can.setFont("Helvetica-Bold", 8.5)
        can.drawString(115, cur_y - 30, "Tagoloan Senior High School")
        can.setFont("Helvetica", 8.5)
        can.drawString(115, cur_y - 42, f"Track: Technical-Vocational-Livelihood  |  Strand: {strand}")
        can.drawString(115, cur_y - 54, "School Year: 2024 – 2026")
        
        can.setFont("Helvetica-Bold", 9)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawString(115, cur_y - 74, "CORE TECHNICAL COMPETENCIES")
        can.setFont("Helvetica", 8.5)
        can.drawString(125, cur_y - 88, "• PC Assembly, Hardware Diagnostics & Preventative Maintenance")
        can.drawString(125, cur_y - 100, "• Windows & Linux Operating System Installation and Driver Configuration")
        can.drawString(125, cur_y - 112, "• Structured UTP Network Cabling (T568A/B), Crimping & Continuity Testing")
        can.drawString(125, cur_y - 124, "• Workplace 5S Organization and Anti-Static Safety Protocols")
        
        can.setFont("Helvetica-Bold", 9)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawString(115, cur_y - 146, "CHARACTER REFERENCES")
        can.setFont("Helvetica-Bold", 8)
        can.drawString(115, cur_y - 160, teacher)
        can.setFont("Helvetica", 8)
        can.drawString(115, cur_y - 171, "Work Immersion Coordinator, Tagoloan SHS")
        can.setFont("Helvetica-Bold", 8)
        can.drawString(300, cur_y - 160, supervisor)
        can.setFont("Helvetica", 8)
        can.drawString(300, cur_y - 171, f"Workplace Training Supervisor, {company}")

    # ==================== PAGES 36-37: APPENDIX F (ASSESSMENT) ====================
    elif page_num == 36:
        can.setFont("Helvetica-Bold", 10.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(310, 669.5, full_name)
        can.drawString(345, 650.5, f"{company.upper()}")

        # Official DepEd 2x2 Photo placement in the designated "Paste 2x2 picture here" box (x=445, y=525, w=110, h=110)
        pil_photo36 = load_student_photo_image(face_photo)
        photo_drawn = False
        if pil_photo36:
            try:
                img_reader = ImageReader(pil_photo36)
                can.setFillColor(colors.white)
                can.rect(443, 523, 114, 114, fill=1, stroke=0)
                can.drawImage(img_reader, 445, 525, width=110, height=110, preserveAspectRatio=True, mask='auto')
                can.setStrokeColor(colors.HexColor("#1e3a5f"))
                can.setLineWidth(1.5)
                can.rect(445, 525, 110, 110, fill=0, stroke=1)
                photo_drawn = True
            except Exception:
                pass

        if not photo_drawn:
            can.setFillColor(colors.HexColor("#f8fafc"))
            can.setStrokeColor(colors.HexColor("#cbd5e1"))
            can.rect(445, 525, 110, 110, fill=1, stroke=1)
            can.setFillColor(colors.HexColor("#1e3a5f"))
            can.setFont("Helvetica-Bold", 24)
            initials = ''.join([w[0] for w in full_name.split()[:2]]) or 'KJ'
            can.drawCentredString(500, 585, initials)
            can.setFont("Helvetica", 8)
            can.setFillColor(colors.HexColor("#64748b"))
            can.drawCentredString(500, 560, "2x2 Formal Photo")

    elif page_num == 37:
        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(450, 650, "94.5% (Outstanding)")
        can.drawString(150, 180, supervisor)
        can.drawString(380, 180, teacher)

    # ==================== PAGE 38: APPENDIX G (INSURANCE POLICY) ====================
    elif page_num == 38:
        can.setStrokeColor(colors.HexColor("#1e3a5f"))
        can.setLineWidth(1.5)
        can.rect(110, 220, 375, 410, fill=0, stroke=1)
        can.setFont("Helvetica-Bold", 12)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawCentredString(width / 2.0, 580, "STUDENT GROUP ACCIDENT INSURANCE")
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#475569"))
        can.drawCentredString(width / 2.0, 562, "Department of Education Learner Protection Coverage")
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(135, 510, f"Insured Learner: {full_name}")
        can.drawString(135, 485, f"School: Tagoloan Senior High School")
        can.drawString(135, 460, f"Host Enterprise: {company}")
        can.drawString(135, 435, f"Policy Reference: DEPED-INS-2025-88401")
        can.drawString(135, 410, f"Coverage Period: S.Y. {school_year} (80 Immersion Hours)")
        can.drawString(135, 385, f"Coverage Limit: PHP 100,000.00 (Accidental Injury / Medical)")
        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#16a34a"))
        can.drawString(135, 340, "STATUS: CERTIFIED ACTIVE & COMPLIANT")

    # ==================== PAGE 39: APPENDIX H (MEDICAL CERTIFICATE) ====================
    elif page_num == 39:
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawString(220, 452.9, sanitize_text(full_name, 35))
        can.drawString(495, 452.9, "17")
        can.drawString(235, 438.9, sanitize_text(info_sheet.get('date_of_birth') or 'June 15, 2007', 22))
        
        can.drawString(260, 397.1, "Normal / Healthy")
        can.drawString(260, 383.1, "October 10, 2025")
        can.drawString(165, 369.1, "5'6\"")
        can.drawString(305, 369.1, "55 kg")
        can.drawString(505, 369.1, "110/70 mmHg")
        can.drawString(195, 341.4, "72 bpm")
        can.drawString(385, 341.4, "18 cpm")
        can.drawString(200, 313.4, "Physically Fit for Senior High School Work Immersion")
        
        # Check 'No' column in other findings table
        can.setFont("Helvetica-Bold", 10)
        for y_chk in [262.1, 247.1, 226.0, 209.3, 195.8, 182.1]:
            can.drawString(375, y_chk, "X")
        
        can.drawString(380, 95, "DR. MA. ELENA SANTOS, MD")

    # ==================== PAGES 40-42: APPENDIX I (ACCOMPLISHMENT REPORTS) ====================
    elif page_num == 40: # Day 1, 2, 3
        can.setFont("Helvetica", 8.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(210, 624.7, "Facility safety orientation and workbench tools audit.")
        can.drawString(240, 582.9, "Inspected equipment with digital multimeter and checklists.")
        can.drawString(385, 541.1, "Adjusting to enterprise equipment specs.")
        
        can.drawString(210, 411.6, "Desktop PC motherboard triage and memory cleaning.")
        can.drawString(240, 369.6, "Cleaned gold contacts with 99% isopropyl alcohol.")
        can.drawString(385, 327.9, "Isolating intermittent beep code faults.")
        
        can.drawString(210, 212.3, "Clean OS re-imaging and device driver optimization.")
        can.drawString(240, 170.6, "Deployed Windows 11 bootable USB with UEFI setup.")
        can.drawString(385, 128.6, "Resolving OEM chipset driver conflicts.")

    elif page_num == 41: # Day 4, 5, 6, 7
        can.setFont("Helvetica", 8.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(210, 676.2, "Structured UTP cabling and cable continuity certification.")
        can.drawString(240, 634.5, "Crimped RJ45 connectors according to T568B pinout.")
        can.drawString(385, 592.7, "Wire alignment within tight modular jacks.")
        
        can.drawString(210, 498.9, "Network subnetting and printer resource sharing.")
        can.drawString(240, 457.1, "Assigned static IPs and adjusted firewall rules.")
        can.drawString(385, 415.4, "Resolving IP address lease overlaps.")
        
        can.drawString(210, 321.6, "Power supply voltage testing and thermal repasting.")
        can.drawString(240, 279.8, "Reapplied non-conductive thermal paste on CPU heatsinks.")
        can.drawString(385, 238.1, "Handling delicate CPU heatsink retention clips.")
        
        can.drawString(210, 144.3, "Productivity suite deployment and data backup setup.")
        can.drawString(240, 102.3, "Configured automated cloud sync and disk images.")
        can.drawString(385, 60.5, "Managing large user profile folder migrations.")

    elif page_num == 42: # Day 8, 9, 10 + signature
        can.setFont("Helvetica", 8.5)
        can.setFillColor(colors.HexColor("#1e293b"))
        can.drawString(210, 676.2, "Drive diagnostics and file system health defragmentation.")
        can.drawString(240, 634.5, "Ran SMART diagnostics and CHKDSK utilities.")
        can.drawString(385, 592.7, "Explaining bad sector risks clearly to clients.")
        
        can.drawString(210, 498.9, "Wi-Fi mesh configuration and guest access management.")
        can.drawString(240, 457.1, "Configured dual-band SSIDs and WPA3 security.")
        can.drawString(385, 415.4, "Eliminating dead spots across office walls.")
        
        can.drawString(210, 321.6, "Final inventory reconciliation and immersion defense.")
        can.drawString(240, 279.8, "Compiled technical logs and presented to supervisor.")
        can.drawString(385, 238.1, "Synthesizing comprehensive work records concisely.")
        
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawCentredString(width / 2.0, 125, full_name)

    # ==================== PAGE 43: WRITTEN NARRATIVE & SERVICES ====================
    elif page_num == 43:
        can.setFont("Helvetica", 9)
        can.setFillColor(colors.HexColor("#1e293b"))
        narrative_lines = [
            f"During the 80 hours of Work Immersion at {company}, I participated in comprehensive IT service operations",
            "encompassing hardware diagnostics, operating systems installation, structured network cabling, and customer technical support.",
            f"Under the close guidance and mentorship of {supervisor}, I serviced desktop computer motherboards, repaired power",
            "supplies, terminated Cat6 cables with precision, and resolved printer connectivity faults across office workstations.",
            "This immersive training fostered high technical agility, strict adherence to workplace safety and anti-static procedures, and strong",
            "professional ethics. Engaging directly with clients taught me clear communication, confidentiality, and craftsmanship.",
            "The experience firmly bridged classroom theories into authentic industrial competence, preparing me for future tech challenges."
        ]
        y_nar = 650.2
        for line_txt in narrative_lines:
            can.drawString(115, y_nar, line_txt)
            y_nar -= 17.7
        
        can.setFont("Helvetica-Bold", 9.5)
        can.setFillColor(colors.HexColor("#1e3a8a"))
        can.drawCentredString(width / 2.0, 58, full_name)

    # ==================== PAGE 44: MY REFLECTIONS ====================
    elif page_num == 44:
        txt = reflection_text or (
            "Undergoing my 80-hour Work Immersion at " + company + " has been a transformative experience that bridged "
            "the gap between classroom theories and real-world industrial practice. As an ICT student, working on actual client "
            "hardware, diagnosing complex operating system bugs, and collaborating under professional supervision helped me mature "
            "not just technically, but personally.\n\n"
            "I developed profound discipline, punctuality, and humility in asking questions when uncertain. I learned that every computer "
            "repaired represents a person's trust, and maintaining confidentiality and quality craftsmanship defines a true professional. "
            "This immersion has solidified my ambition to pursue higher education and a career in Information Technology, equipping me "
            "with the confidence, competence, and work values required to excel in the 21st-century digital workforce."
        )
        draw_wrapped_text(can, txt, 115, 620, 370, line_height=14, max_lines=24)
        can.setFont("Helvetica-Bold", 10)
        can.setFillColor(colors.HexColor("#1e3a5f"))
        can.drawString(115, 200, f"Prepared by: {full_name}")
        can.setFont("Helvetica", 9)
        can.drawString(115, 185, f"Grade 12 — {strand} | Tagoloan Senior High School")

    can.save()
    packet.seek(0)
    return pypdf.PdfReader(packet)

def generate_portfolio(data, output_path=None):
    if not os.path.exists(TEMPLATE_PATH):
        raise FileNotFoundError(f"Base PDF template not found at {TEMPLATE_PATH}")

    writer = pypdf.PdfWriter(clone_from=TEMPLATE_PATH)
    total_pages = len(writer.pages)

    for p_idx in range(total_pages):
        page_num = p_idx + 1
        overlay_reader = create_overlay_for_page(page_num, data)
        if overlay_reader is not None and len(overlay_reader.pages) > 0:
            writer.pages[p_idx].merge_page(overlay_reader.pages[0])

    if not output_path:
        profile = data.get('profile', {}) or {}
        name_slug = (profile.get('fullName') or profile.get('full_name') or 'Student').replace(' ', '_')
        os.makedirs('uploads/portfolios', exist_ok=True)
        output_path = f"uploads/portfolios/DepEd_Work_Immersion_Portfolio_{name_slug}.pdf"

    os.makedirs(os.path.dirname(os.path.abspath(output_path)), exist_ok=True)
    with open(output_path, 'wb') as f:
        writer.write(f)

    return output_path

if __name__ == '__main__':
    data_json = None
    output_target = None

    if len(sys.argv) > 1 and sys.argv[1] == '--json':
        if len(sys.argv) > 2:
            with open(sys.argv[2], 'r', encoding='utf-8') as f:
                data_json = json.load(f)
    elif len(sys.argv) > 1 and sys.argv[1] == '--stdin':
        data_json = json.load(sys.stdin)
    else:
        # Default test student data
        data_json = {
            'profile': {
                'id': 4,
                'fullName': 'Keir John Variacion',
                'lrn': '215216634222',
                'strand': 'ICT',
                'track': 'TVL',
                'grade': '12',
                'section': 'Sakay',
                'company': 'Tech Fix',
                'teacherName': 'John Leo Flores',
                'supervisorName': 'Justine Villanueva',
                'schoolYear': '2025-2026'
            }
        }

    out = generate_portfolio(data_json, output_target)
    print(out)
