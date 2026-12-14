# Reporting a security issue

Use **Security → Report a vulnerability** on this repository when private reporting is available. If that option is missing, open an issue titled “Private reporting channel requested” with no technical details. Wait for a private channel before sharing a reproduction.

Include the ModuleParcel version, PHP version, operating system and a minimal synthetic example. Remove credentials, customer information and proprietary code. Do not upload merchant archives or private reports.

## Scope

Reports about ModuleParcel itself are welcome. For a problem with a third-party module, contact its maintainer directly.

ModuleParcel checks selected metadata and file names. It cannot certify a ZIP as trustworthy. Use current PHP and ZIP libraries, limit resources and keep tests separate from production shops. Review JSON and HTML for identifying metadata before sharing them.
