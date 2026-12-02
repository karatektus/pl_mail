**HTML mail written as XHTML keeps its styles.** Many newsletter templates declare the XHTML
namespace on `<html>`, and such a mail was stored without any of its stylesheet: spacing, link
styles and image layout were lost, and a tracking pixel could leave an empty band at the top. The
stylesheet is now applied, and an upgrade task cleans the mail already received the same way.
