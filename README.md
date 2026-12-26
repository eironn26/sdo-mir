# 🏫 Monthly Individual Accomplishment Report System (SDO-MIR)

A web-based reporting and monitoring system developed for the Schools Division Office of Muntinlupa. Designed to streamline the preparation, submission, review, approval, and monitoring of individual accomplishment reports and school monitoring activities.

**Live System:** https://cid.deped-muntinlupa.com

---

## ✨ Overview

SDO-MIR provides a centralized platform for managing personnel accomplishment reports, school visits, supporting documents, and administrative monitoring.

The system includes two major reporting modules:

- **CID Form 1** – Monthly Individual Accomplishment Reports.
- **CID Form 2** – School monitoring and technical assistance records through the VISIT Tool.

It supports role-based access, digital signatures, document uploads, reporting workflows, and administrative oversight.

## 🚀 Features

| Feature | Description |
|---|---|
| 📋 **Accomplishment Reports** | Create, edit, and manage monthly individual accomplishment reports. |
| 🏫 **School Monitoring** | Record school visits, monitoring activities, and technical assistance through CID Form 2. |
| 📎 **MOV Management** | Upload, preview, organize, and download Means of Verification files. |
| ✍️ **Digital Signatures** | Manage electronic signatures and signature snapshots for report records. |
| 🔄 **Approval Workflow** | Draft, Submitted, Noted, and Approved report statuses. |
| 👥 **User Management** | Manage user accounts, roles, and account status. |
| 📊 **Admin Dashboard** | Monitor users, reports, school visits, uploaded files, and system activity. |
| 🔍 **Search & Filtering** | Search and filter reports, users, and monitoring records. |
| 📄 **PDF Export** | Generate printable A4 landscape reports. |
| 🛡️ **Role-Based Access** | Control access based on administrator and user permissions. |
| 📱 **Responsive Interface** | Accessible through modern desktop and mobile browsers. |

---

## 🧪 Technology Stack

### Backend
- **PHP** – Native PHP REST API backend.
- **PDO** – Database connectivity and prepared SQL statements.
- **SQLite** – Lightweight relational database.
- **PHP Sessions** – Session-based authentication.
- **Apache** – Web server and request routing.

### Frontend
- **React** – Component-based user interface.
- **TypeScript** – Type-safe application development.
- **JavaScript** – Frontend application logic.
- **CSS3** – Responsive styling and interface design.
- **esbuild** – Frontend bundling.

### Hosting & Deployment
- **cPanel** – Web hosting and file management.
- **Apache .htaccess** – API routing, SPA routing, and access protection.
- **HTTPS** – Secure website access.

---

## 🏗️ System Architecture

```text
              USER / ADMIN
                   |
                   v
             REACT FRONTEND
             (HTML / CSS / JS)
                   |
                   | REST API
                   v
              PHP BACKEND
              (api/index.php)
                   |
                   v
              PDO / SQLite
                   |
                   v
             MIR DATABASE
                   |
          +--------+--------+
          |                 |
          v                 v
       REPORTS          FILE STORAGE
       RECORDS          MOV / SIGNATURES
```

---

## 🗂️ Project Structure

The following represents the main application components:

```text
sdo-mir/
│
├── api/
│   └── index.php          # Native PHP REST API
│
├── assets/
│   ├── app.js             # Bundled React application
│   └── app.css            # Application styles
│
├── data/                  # Runtime database and files
│   ├── mir.sqlite3
│   ├── files/
│   └── sessions/
│
├── .htaccess              # Apache routing and security
├── index.html             # Frontend entry point
└── README.md              # Project documentation
```

**Note:** The `data/` directory contains runtime application data and must not be included in a public source-code repository.

---

## 📊 Administration Monitoring

The administration module provides centralized monitoring tools:

### Overview
- Total registered users.
- Reports grouped by status.
- School visit records.
- Uploaded file counts.
- Weekly sign-ins.
- Recent system activity.

### User Management
- Search and filter users.
- Manage account roles and statuses.
- View individual user activity.
- Monitor report and school visit records.

### Reports Monitoring
- View reports across users.
- Monitor submission statuses.
- Search and filter report records.
- Track submission activity.

### Activity Log
- Monitor recorded system activities.
- Search and filter audit entries.
- Track important administrative actions.

---

## 🔄 Reporting Workflow

Reports follow a structured review and approval process:

```text
       DRAFT
          |
          v
      SUBMITTED
          |
          v
        NOTED
          |
          v
       APPROVED
```

Returned reports can be revised and resubmitted.

The system also supports report versioning and signature records to help maintain document integrity throughout the review process.

---

## 📁 File & Document Management

The application supports:
- MOV document uploads.
- File validation based on allowed extensions and file signatures.
- File size restrictions.
- Signature image uploads.
- Organized document storage.
- Downloadable MOV archives.
- Secure file access through application endpoints.

---

## 🔐 Security Practices

The application implements several security measures:

- Session-based authentication.
- HTTP-only session cookies.
- SameSite cookie configuration.
- Role-based access control.
- PDO prepared statements.
- CSRF protection.
- API rate limiting.
- Upload validation.
- Apache directory listing protection.
- Restricted access to sensitive files and directories.
- Security-related HTTP response headers.

---

## 🌐 Deployment

SDO-MIR is deployed through cPanel hosting.

The production environment uses:

- Apache web server.
- Native PHP backend.
- SQLite database.
- Bundled React frontend.
- `.htaccess` URL rewriting and access protection.
- HTTPS-enabled domain.

**Live Application:** https://cid.deped-muntinlupa.com

---

## ⚠️ Important Repository Notes

For security and privacy, the following files and directories should not be committed to a public repository:

- `data/`
- SQLite database files.
- Uploaded MOV documents.
- User signatures.
- Session files.
- Private backups.
- Environment files containing credentials.
- Personal or confidential user information.

Only sanitized application source code and non-sensitive project documentation should be published.

---

## 📄 Project Information

**Project:** Monthly Individual Accomplishment Report System (SDO-MIR)  
**Organization:** Schools Division Office of Muntinlupa  
**Platform:** Web-Based Reporting and Monitoring System  
**Deployment:** cPanel Hosting  
**Database:** SQLite  

---

**Developed to support efficient digital reporting, monitoring, and administrative workflows.**
