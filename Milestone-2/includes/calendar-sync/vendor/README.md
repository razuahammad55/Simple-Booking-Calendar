# Bundled iCalendar parser

Bluebird Booking uses the iCalendar reader and recurrence iterator from
[sabre/vobject 4.5.9](https://github.com/sabre-io/vobject/tree/4.5.9)
(BSD-3-Clause; see `vobject/LICENSE`). Its PHP namespaces have been prefixed
with `BBE_Vendor` so they do not conflict with other WordPress plugins.
`Recur/EventIterator.php` and `Recur/RRuleIterator.php` additionally accept an
optional work-budget callback. Bluebird uses it to bound recurrence searches,
including work performed inside the iterator constructor; exhausting the budget
rejects the whole feed rather than accepting a partial snapshot.

`xml/XmlSerializable.php` is the interface required to load VObject's nodes,
from [sabre/xml 2.2.11](https://github.com/sabre-io/xml/tree/2.2.11)
(BSD-3-Clause; see `xml/LICENSE`). Only the text iCalendar reader is used;
XML and vCard parsing, writing and repair are not used. Calendar input is
required to be UTF-8, so this path does not require the optional PHP mbstring
extension.
