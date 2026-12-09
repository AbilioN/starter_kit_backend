# Import & export
Where: menu Management > Import & export (/data). Importing needs data-import plus the permission to create what you import (for contacts, contact-create); undoing an import needs the permission to delete it (contact-delete); exporting needs data-export plus the permission to read it (contact-read).
- What can be moved: users, appointments and contacts.
- Import: choose a CSV or Excel file and what it holds. The columns are matched to fields automatically from their names (Portuguese, English, Spanish and French headers are recognised); correct any match by hand. "Check" is a dry run that writes nothing and lists every line it would refuse and why. Then import.
- An import only creates records; it never changes existing ones.
- Undo: the history lists every import, shared with everyone who may import, so a colleague can undo it too. "Undo" removes what that import created, except records someone has changed since (for contacts, also those given a deal or activity).
- Export: choose what to export, the columns and the filters, and a password of at least 8 characters. The file is a password-protected zip; without the password nobody can open it, and the password is not kept anywhere, so write it down. An export only contains what you yourself may read.
- Every import, export and download is recorded in the audit log.
